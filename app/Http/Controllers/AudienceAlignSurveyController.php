<?php

namespace App\Http\Controllers;

use App\Models\ApiCountry;
use App\Models\ApiLanguage;
use App\Models\AudienceAlignDefinition;
use App\Models\Country;
use App\Models\Language;
use App\Models\Project;
use App\Models\Question;
use App\Models\Survey;
use App\Models\SurveyQuestionOption;
use App\Models\SurveyQuotaQualification;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AudienceAlignSurveyController extends Controller
{
    protected ?array $questionColumnNullable = null;
    /**
     * Sync allocated surveys from Audience-Align (GET survey/allocated_surveys) into surveys table
     * using pagination + concurrent sub-resource fetching for large datasets.
     */
    public function syncSurveys(Request $request)
    {
        // if (function_exists('set_time_limit')) {
        //     @set_time_limit(0);
        // }

        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return $this->errorResponse($request, 'Audience-Align (AA) project not found.');
            }

            // $query = array_filter(
            //     $request->only(['countryId', 'languageId', 'studyTypeId', 'verticalId']),
            //     fn ($v) => $v !== null && $v !== ''
            // );

            // $endpoint = '/survey/allocated_surveys' . (! empty($query) ? '?' . http_build_query($query) : '');
            // $cacheKey = 'aa_allocated_surveys_' . $supplier->id . '_' . md5(json_encode($query));

            $headers = [
                'X-Authorization' => '7c99507b769318c32ca355f9eca84751c1c9adfffe6f316592495faedd6a34cd',
                'X-Account-Id'    => '17dceb41b4c10863f2334833884d3066',
            ];

            $response = Http::withHeaders($headers)
                ->get('https://api.audience-align.com/supply-v1/survey/allocated_surveys');

            if (! $response->successful()) {
                $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());

                if ($response->status() === 429) {
                    $retryAfter = (int) ($response->header('Retry-After') ?? 0);
                    if ($retryAfter <= 0 && preg_match('/(\d+)\s*seconds?/i', $detail, $matches)) {
                        $retryAfter = (int) $matches[1];
                    }
                //   $retryAfter = max(10, $retryAfter ?: $cacheSeconds);
                //  Cache::put($cooldownKey, now()->timestamp + $retryAfter, now()->addSeconds($retryAfter));
                }

                throw new \RuntimeException(
                    "Unable to fetch Audience-Align (HTTP {$response->status()}): {$detail}"
                );
            }

            $payload = $response->json() ?? [];
            if (isset($payload['status']) && $payload['status'] === false) {
                throw new \RuntimeException($payload['message'] ?? "Audience-Align API returned status=false.");
            }

            $allRows = collect($payload['surveys'] ?? data_get($payload, 'data') ?? data_get($payload, 'result.data') ?? []);
            $requestCount = $allRows->count();
            $apiSurveyIds = $allRows
                ->map(fn ($item) => (string) ($item['surveyId'] ?? $item['id'] ?? ''))
                ->filter()
                ->unique()
                ->values();

            $perPage = max(1, min((int) $request->input('per_page', 25), 200));
            $page = max(1, (int) $request->input('page', 1));
            $paginatedRows = new LengthAwarePaginator(
                $allRows->forPage($page, $perPage)->values(),
                $requestCount,
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->except('page')]
            );

            $pageItems = collect($paginatedRows->items())
                ->filter(fn ($item) => is_array($item) && trim((string) ($item['surveyId'] ?? $item['id'] ?? '')) !== '')
                ->values();

            $countryMap = Schema::hasTable('api_countries')
                ? ApiCountry::where('api_id', $supplier->id)->pluck('country_id', 'api_country_id')
                : collect();

            $languageMap = Schema::hasTable('api_languages')
                ? ApiLanguage::where('api_id', $supplier->id)->pluck('language_id', 'api_language_id')
                : collect();

            $fetchSubResources = ! $request->boolean('skip_sub_resources', false);
            $subResourcesBySurvey = $fetchSubResources
                ? $this->fetchSubResourcesConcurrently($supplier, $pageItems)
                : ['qualifications' => [], 'quotas' => []];

            $syncedOnPage = 0;

            DB::transaction(function () use (
                $supplier,
                $pageItems,
                $countryMap,
                $languageMap,
                $fetchSubResources,
                $subResourcesBySurvey,
                $page,
                $apiSurveyIds,
                &$syncedOnPage
            ) {
                foreach ($pageItems as $item) {
                    $surveyId = trim((string) ($item['surveyId'] ?? $item['id'] ?? ''));
                    if ($surveyId === '') {
                        continue;
                    }

                    $extCountryId = trim((string) ($item['countryId'] ?? $item['country_id'] ?? ''));
                    $extLanguageId = trim((string) ($item['languageId'] ?? $item['language_id'] ?? ''));
                    $countryId = $extCountryId !== '' ? ($countryMap[$extCountryId] ?? null) : null;
                    $languageId = $extLanguageId !== '' && isset($languageMap[$extLanguageId])
                        ? (int) $languageMap[$extLanguageId]
                        : null;

                    $verticalId = isset($item['verticalId']) ? (string) $item['verticalId'] : null;
                    $category = ($item['verticalName'] ?? $item['category'] ?? 'Consumer');

                    $collectPii = $item['collectPII'] ?? false;
                    $piiCollection = filter_var($collectPii, FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No';
                    $survey = Survey::updateOrCreate(
                        [
                            'project_id' => $surveyId,
                            'api_project_id' => $supplier->id,
                        ],
                        [
                            'project_code' => $item['surveyCode'] ?? $surveyId,
                            'project_name' => $item['surveyName'] ?? $item['name'] ?? $surveyId,
                            'country_id' => $countryId,
                            'language_id' => $languageId,
                            'category' => $category,
                            'currency' => $item['currency'] ?? 'USD',
                            'audience_type' => $item['audienceType'] ?? 'B2C',
                            'pii_collection' => $piiCollection,
                            'application_download' => 'No',
                            'facial_coding' => 'No',
                            'project_ir' => $item['IR'] ?? $item['ir'] ?? null,
                            'project_loi' => $item['LOI'] ?? $item['loi'] ?? null,
                            'cpi' => $item['CPI'] ?? $item['cpi'] ?? null,
                            'quota' => $item['completesNeeded'] ?? $item['quota'] ?? 0,
                            'project_start_date' => ! empty($item['surveyStartDate'])
                                ? Carbon::parse($item['surveyStartDate'])->format('Y-m-d')
                                : now()->format('Y-m-d'),
                            'project_end_date' => ! empty($item['surveyEndDate'])
                                ? Carbon::parse($item['surveyEndDate'])->format('Y-m-d')
                                : null,
                            'live_url' => $item['liveLink'] ?? $item['entryLink'] ?? null,
                            'test_url' => $item['testLink'] ?? ($item['liveLink'] ?? null),
                            'status' => $this->normalizeStatus($item['status'] ?? 'Live'),
                            'device_type' => $this->resolveDeviceType($item),
                           'target_spec' => null,
                            'updated_at' => now(),
                        ]
                    );

                    if ($fetchSubResources) {
                        $quals = $subResourcesBySurvey['qualifications'][$surveyId] ?? null;
                        if (is_array($quals)) {
                            $this->persistSurveyQualifications($supplier, $survey, $quals);
                        }

                        $quotas = $subResourcesBySurvey['quotas'][$surveyId] ?? null;
                        if (is_array($quotas)) {
                            $this->persistSurveyQuotas($supplier, $survey, $quotas);
                        }
                    }

                    $syncedOnPage++;
                }

                if ($page === 1) {
                    if ($apiSurveyIds->isNotEmpty()) {
                        Survey::where('api_project_id', $supplier->id)
                            ->whereNotIn('project_id', $apiSurveyIds->all())
                            ->update(['status' => 'Pause']);
                    } else {
                        Survey::where('api_project_id', $supplier->id)
                            ->update(['status' => 'Pause']);
                    }
                }
            });

            $updatedCount = Survey::where('api_project_id', $supplier->id)
                ->where('status', 'Live')
                ->count();

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => 'Audience-Align surveys synced successfully.',
                    'request_count' => $requestCount,
                    'synced_on_page' => $syncedOnPage,
                    'updated_count' => $updatedCount,
                    'per_page' => $paginatedRows->perPage(),
                    'current_page' => $paginatedRows->currentPage(),
                    'last_page' => $paginatedRows->lastPage(),
                    'has_more_pages' => $paginatedRows->hasMorePages(),
                    'next_page_url' => $paginatedRows->nextPageUrl(),
                ]);
            }

            return view('survey.api_aa_response', [
                'updatedCount' => $updatedCount,
                'syncedOnPage' => $syncedOnPage,
                'requestCount' => $requestCount,
                'content' => 'Audience-Align surveys synced successfully.',
                'paginator' => $paginatedRows,
                'supplierId' => $supplier->id,
            ]);
        } catch (\Throwable $th) {
            return $this->errorResponse($request, $th->getMessage());
        }
    }

    /**
     * Fetch (and optionally sync) qualifications for one survey: GET survey/survey_qualifications.
     */
    public function surveyQualifications(Request $request, string $surveyId)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return response()->json(['status' => false, 'message' => 'Audience-Align (AA) project not found.'], 404);
            }

            $data = $this->fetchSurveySubResource($supplier, '/survey/survey_qualifications', $surveyId);

            if ($request->boolean('sync', true)) {
                $survey = Survey::where('project_id', $surveyId)
                    ->where('api_project_id', $supplier->id)
                    ->first();

                if ($survey) {
                    $list = $data['qualifications'] ?? data_get($data, 'data') ?? data_get($data, 'result.data') ?? [];
                    $this->persistSurveyQualifications($supplier, $survey, is_array($list) ? $list : []);
                }
            }

            return response()->json(['status' => true, 'data' => $data]);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
        }
    }

    /**
     * Fetch (and optionally sync) quotas for one survey: GET survey/survey_quotas.
     */
    public function surveyQuotas(Request $request, string $surveyId)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return response()->json(['status' => false, 'message' => 'Audience-Align (AA) project not found.'], 404);
            }

            $data = $this->fetchSurveySubResource($supplier, '/survey/survey_quotas', $surveyId);

            if ($request->boolean('sync', true)) {
                $survey = Survey::where('project_id', $surveyId)
                    ->where('api_project_id', $supplier->id)
                    ->first();

                if ($survey) {
                    $list = $this->extractQuotaList(is_array($data) ? $data : []);
                    $this->persistSurveyQuotas($supplier, $survey, $list);
                }
            }

            $items = isset($survey) && $survey
                ? $survey->fresh('surveyQuotaQualifications')
                    ->resolveQuotaQualificationDisplayItems()
                    ->values()
                : collect();

            return response()->json([
                'status' => true,
                'data' => $data,
                'items' => $items,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
        }
    }

    /**
     * Fetch live progress for one survey: GET survey/survey_progress.
     */
    public function surveyProgress(Request $request, string $surveyId)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return response()->json(['status' => false, 'message' => 'Audience-Align (AA) project not found.'], 404);
            }

            $data = $this->fetchSurveySubResource($supplier, '/survey/survey_progress', $surveyId);

            return response()->json(['status' => true, 'data' => $data]);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
        }
    }

    /**
     * Update survey redirects on Audience-Align: PUT survey/survey_redirects.
     */
    public function updateRedirects(Request $request, string $surveyId)
    {
        $validated = $request->validate([
            'complete' => ['nullable', 'string', 'max:500', 'regex:/^https?:\/\//i'],
            'terminate' => ['nullable', 'string', 'max:500', 'regex:/^https?:\/\//i'],
            'over_quota' => ['nullable', 'string', 'max:500', 'regex:/^https?:\/\//i'],
            'quality_termination' => ['nullable', 'string', 'max:500', 'regex:/^https?:\/\//i'],
            'survey_close' => ['nullable', 'string', 'max:500', 'regex:/^https?:\/\//i'],
        ]);

        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return response()->json(['status' => false, 'message' => 'Audience-Align (AA) project not found.'], 404);
            }

            $c2sBase = rtrim((string) config('app.url'), '/') . '/c2s';
            $redirects = [
                'complete' => $validated['complete'] ?? ($c2sBase . '?ccode=[respondent_id]&status=1'),
                'terminate' => $validated['terminate'] ?? ($c2sBase . '?ccode=[respondent_id]&status=2'),
                'over_quota' => $validated['over_quota'] ?? ($c2sBase . '?ccode=[respondent_id]&status=3'),
                'quality_termination' => $validated['quality_termination'] ?? ($c2sBase . '?ccode=[respondent_id]&status=4'),
                'survey_close' => $validated['survey_close'] ?? ($c2sBase . '?ccode=[respondent_id]&status=2'),
            ];

            $url = rtrim((string) $supplier->url, '/') . '/survey/survey_redirects';
            $token = $this->generateToken($supplier, $url);

            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders([
                    'X-Account-Id' => $supplier->supplier_id,
                    'X-Authorization' => $token,
                    'X-Survey-Id' => $surveyId,
                ])
                ->put($url, $redirects);

            if (! $response->successful()) {
                $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());

                return response()->json([
                    'status' => false,
                    'message' => "Unable to update Audience-Align redirects (HTTP {$response->status()}): {$detail}",
                ], 500);
            }

            return response()->json([
                'status' => true,
                'message' => 'Survey redirects updated successfully.',
                'redirects' => $redirects,
                'data' => $response->json() ?? [],
            ]);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
        }
    }

    protected function resolveSupplier(Request $request): ?Project
    {
        if ($request->filled('supplier_id')) {
            return Project::findOrFail($request->integer('supplier_id'));
        }

        return Project::where('code', 'AA')->first();
    }

    /**
     * Fetch qualifications and quotas concurrently in chunks using Http::pool, with a 60s per-survey cache.
     */
    protected function fetchSubResourcesConcurrently(Project $supplier, \Illuminate\Support\Collection $pageItems): array
    {
        $qualifications = [];
        $quotas = [];

        $baseUrl = rtrim((string) $supplier->url, '/');
        $qualUrl = $baseUrl . '/survey/survey_qualifications';
        $quotaUrl = $baseUrl . '/survey/survey_quotas';
        $tokenUrl = $baseUrl . '/authorization/token';

        $surveyIds = $pageItems
            ->map(fn ($item) => trim((string) ($item['surveyId'] ?? $item['id'] ?? '')))
            ->filter()
            ->unique()
            ->values();

        foreach ($surveyIds->chunk(10) as $chunkIds) {
            $pending = [];

            foreach ($chunkIds as $surveyId) {
                $qualCacheKey = "aa_survey_qual_{$supplier->id}_{$surveyId}";
                if (Cache::has($qualCacheKey)) {
                    $qualifications[$surveyId] = Cache::get($qualCacheKey);
                } else {
                    $pending["qual_{$surveyId}"] = [
                        'type' => 'qualifications',
                        'surveyId' => $surveyId,
                        'url' => $qualUrl,
                        'cacheKey' => $qualCacheKey,
                    ];
                }

                $quotaCacheKey = "aa_survey_quota_{$supplier->id}_{$surveyId}";
                if (Cache::has($quotaCacheKey)) {
                    $quotas[$surveyId] = Cache::get($quotaCacheKey);
                } else {
                    $pending["quota_{$surveyId}"] = [
                        'type' => 'quotas',
                        'surveyId' => $surveyId,
                        'url' => $quotaUrl,
                        'cacheKey' => $quotaCacheKey,
                    ];
                }
            }

            if (empty($pending)) {
                continue;
            }

            $tokenResponses = Http::pool(function (Pool $pool) use ($supplier, $tokenUrl, $pending) {
                foreach ($pending as $key => $meta) {
                    $pool->as($key)
                        ->withHeaders(['X-Account-Id' => $supplier->supplier_id])
                        ->post($tokenUrl, [
                            'url' => $meta['url'],
                            'key' => $supplier->supplier_token,
                        ]);
                }
            });

            $authorizedRequests = [];
            foreach ($pending as $key => $meta) {
                $tokenResp = $tokenResponses[$key] ?? null;
                if (! ($tokenResp instanceof Response) || ! $tokenResp->successful()) {
                    continue;
                }

                $hash = $tokenResp->json('hash')
                    ?? $tokenResp->json('data.hash')
                    ?? $tokenResp->json('result.hash')
                    ?? $tokenResp->json('token');

                if (is_string($hash) && trim($hash) !== '') {
                    $authorizedRequests[$key] = array_merge($meta, ['token' => $hash]);
                }
            }

            if (empty($authorizedRequests)) {
                continue;
            }

            $resourceResponses = Http::pool(function (Pool $pool) use ($supplier, $authorizedRequests) {
                foreach ($authorizedRequests as $key => $meta) {
                    $pool->as($key)
                        ->withHeaders([
                            'X-Account-Id' => $supplier->supplier_id,
                            'X-Authorization' => $meta['token'],
                            'X-Survey-Id' => $meta['surveyId'],
                        ])
                        ->get($meta['url']);
                }
            });

            foreach ($authorizedRequests as $key => $meta) {
                $resp = $resourceResponses[$key] ?? null;
                if (! ($resp instanceof Response) || ! $resp->successful()) {
                    continue;
                }

                $body = $resp->json() ?? [];
                $list = $meta['type'] === 'qualifications'
                    ? ($body['qualifications'] ?? data_get($body, 'data') ?? data_get($body, 'result.data') ?? [])
                    : $this->extractQuotaList(is_array($body) ? $body : []);

                if (! is_array($list)) {
                    $list = [];
                }

                Cache::put($meta['cacheKey'], $list, now()->addSeconds(60));

                if ($meta['type'] === 'qualifications') {
                    $qualifications[$meta['surveyId']] = $list;
                } else {
                    $quotas[$meta['surveyId']] = $list;
                }
            }
        }

        return [
            'qualifications' => $qualifications,
            'quotas' => $quotas,
        ];
    }

    protected function fetchWithRateLimit(
        Project $supplier,
        string $endpoint,
        string $cacheKey,
        string $label,
        int $cacheSeconds = 600,
        bool $force = false
    ): array {
        if (! $force && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $cooldownKey = $cacheKey . '_cooldown_until';
        $cooldownUntil = Cache::get($cooldownKey);
        if ($cooldownUntil && now()->timestamp < (int) $cooldownUntil) {
            $remaining = (int) $cooldownUntil - now()->timestamp;
            throw new \RuntimeException(
                "Audience-Align {$label} rate limit active. Try again in {$remaining} seconds."
            );
        }

       $url = rtrim((string) $supplier->url, '/') . $endpoint;
       $token = $this->generateToken($supplier, $url);
        $response = Http::withHeaders([
            'X-Account-Id' => $supplier->supplier_id,
            'X-Authorization' => $token,
        ])->get($url);

        if (! $response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());

            if ($response->status() === 429) {
                $retryAfter = (int) ($response->header('Retry-After') ?? 0);
                if ($retryAfter <= 0 && preg_match('/(\d+)\s*seconds?/i', $detail, $matches)) {
                    $retryAfter = (int) $matches[1];
                }
               $retryAfter = max(10, $retryAfter ?: $cacheSeconds);
           //    Cache::put($cooldownKey, now()->timestamp + $retryAfter, now()->addSeconds($retryAfter));
            }

            throw new \RuntimeException(
                "Unable to fetch Audience-Align (HTTP {$response->status()}): {$detail}"
            );
        }

        $payload = $response->json() ?? [];
        if (isset($payload['status']) && $payload['status'] === false) {
            throw new \RuntimeException($payload['message'] ?? "Audience-Align API returned status=false.");
        }

     //   Cache::put($cacheKey, $payload, now()->addSeconds($cacheSeconds));

        return $payload;
    }

    protected function fetchSurveySubResource(Project $supplier, string $endpoint, string $surveyId): array
    {
        $url = rtrim((string) $supplier->url, '/') . $endpoint;
        $token = $this->generateToken($supplier, $url);

        $response = Http::withHeaders([
            'X-Account-Id' => $supplier->supplier_id,
            'X-Authorization' => $token,
            'X-Survey-Id' => $surveyId,
        ])->get($url);

        if (! $response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());
            throw new \RuntimeException("Audience-Align [{$endpoint}] failed (HTTP {$response->status()}): {$detail}");
        }

        return $response->json() ?? [];
    }

    protected function generateToken(Project $supplier, string $targetUrl): string
    {
        $tokenUrl = rtrim((string) $supplier->url, '/') . '/authorization/token';

        $response = Http::withHeaders([
                'X-Account-Id' => $supplier->supplier_id,
            ])
            ->post($tokenUrl, [
                'url' => $targetUrl,
                'key' => $supplier->supplier_token,
            ]);

        if (! $response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());
            throw new \RuntimeException("Failed to generate Audience-Align authorization token (HTTP {$response->status()}): {$detail}");
        }

        $hash = $response->json('hash')
            ?? $response->json('data.hash')
            ?? $response->json('result.hash')
            ?? $response->json('token');

        if (! is_string($hash) || trim($hash) === '') {
            throw new \RuntimeException('Audience-Align authorization response did not include a token hash.');
        }

        return $hash;
    }

    protected function persistSurveyQualifications(Project $supplier, Survey $survey, array $qualifications): void
    {
        foreach ($qualifications as $qualification) {
            if (! is_array($qualification)) {
                continue;
            }

            $questionId = trim((string) ($qualification['qualificationId'] ?? $qualification['questionId'] ?? $qualification['id'] ?? ''));
            if ($questionId === '') {
                continue;
            }

            $surveyQuestion = $survey->surveyQuestions()->updateOrCreate(
                ['question_id' => $questionId],
                []
            );

            $criteria = $qualification['criteria'] ?? $qualification['conditions'] ?? $qualification['options'] ?? [];
            $optionCodes = [];
            $options = [];
            $mappedOptions = [];

            if (is_array($criteria)) {
                foreach ($criteria as $index => $criterion) {
                    if ( !empty($criterion) && $criterion['validCondition'] === false ) {
                        continue;
                    }
                    if (is_array($criterion)) {
                        $code = (string) ($criterion['conditionCode'] ?? $criterion['optionId'] ?? $criterion['id'] ?? $index);
                        $text = (string) ($criterion['conditionName'] ?? $criterion['optionText'] ?? $criterion['option_text'] ?? $criterion['label'] ?? $code);
                        $quota = (int) ($criterion['quota'] ?? 0);
                    } else {
                        $code = (string) $criterion;
                        $text = $code;
                        $quota = 0;
                    }

                    if ($code === '') {
                        continue;
                    }

                    $optionCodes[] = $code;
                    $options[] = [
                        'survey_question_id' => $surveyQuestion->id,
                        'question_id' => $questionId,
                        'option' => $code,
                        'option_text' => $text,
                        'option_quota' => $quota,
                    ];
                    $mappedOptions[$code] = [
                        'option_text' => $text,
                        'conditionCode' => $code,
                    ];
                }
            }

            if (! empty($optionCodes)) {
                SurveyQuestionOption::where('survey_question_id', $surveyQuestion->id)
                    ->where('question_id', $questionId)
                    ->whereNotIn('option', $optionCodes)
                    ->delete();

                SurveyQuestionOption::upsert(
                    $options,
                    ['survey_question_id', 'option'],
                    ['option_text', 'option_quota']
                );
            } else {
                SurveyQuestionOption::where('survey_question_id', $surveyQuestion->id)
                    ->where('question_id', $questionId)
                    ->delete();
            }

            $type = strtolower(trim((string) ($qualification['type'] ?? $qualification['questionType'] ?? 'SingleSelect')));
            $controlTypeId = match ($type) {
                'multiselect', 'multipunch', 'multi_select', 'checkbox', 'multi' => 4,
                'range', 'numeric', 'number', 'integer' => 6,
                'text', 'openend', 'open_end', 'string' => 2,
                default => 1,
            };

            if ($this->canPersistQuestionWithIds($survey->language_id, $survey->country_id)) {
                Question::updateOrCreate(
                    [
                        'project_id' => $supplier->id,
                        'question_id' => $questionId,
                        'language_id' => $survey->language_id,
                    ],
                    [
                        'country_id' => $survey->country_id,
                        'title' => $qualification['name'] ?? null,
                        'question' => $qualification['question'] ?? $qualification['questionText'] ?? $qualification['name'] ?? null,
                        'mapped_options' => $mappedOptions,
                        'control_type_id' => $controlTypeId,
                    ]
                );
            }
        }
    }

    protected function canPersistQuestionWithIds(?int $languageId, ?int $countryId): bool
    {
        if ($languageId !== null && $countryId !== null) {
            return true;
        }

        $nullable = $this->getQuestionColumnNullable();

        if ($languageId === null && ! ($nullable['language_id'] ?? true)) {
            return false;
        }

        if ($countryId === null && ! ($nullable['country_id'] ?? true)) {
            return false;
        }

        return true;
    }

    protected function getQuestionColumnNullable(): array
    {
        if ($this->questionColumnNullable !== null) {
            return $this->questionColumnNullable;
        }

        $result = ['language_id' => true, 'country_id' => true];
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true) && Schema::hasTable('questions')) {
            $table = DB::getTablePrefix() . 'questions';
            foreach (['language_id', 'country_id'] as $field) {
                $col = DB::selectOne("SHOW COLUMNS FROM `{$table}` WHERE Field = ?", [$field]);
                if ($col) {
                    $result[$field] = strtoupper((string) ($col->Null ?? 'YES')) === 'YES';
                }
            }
        }

        return $this->questionColumnNullable = $result;
    }


    protected function extractQuotaList(array $body): array
    {
        $list = $body['quotas']
            ?? $body['surveyQuotas']
            ?? $body['survey_quotas']
            ?? data_get($body, 'data.quotas')
            ?? data_get($body, 'data')
            ?? data_get($body, 'result.quotas')
            ?? data_get($body, 'result.data')
            ?? (array_is_list($body) ? $body : []);

        if (! is_array($list)) {
            return [];
        }

        if (! array_is_list($list) && (isset($list['quotaId']) || isset($list['qualificationId']) || isset($list['criteria']))) {
            return [$list];
        }

        return $list;
    }

    protected function persistSurveyQuotas(Project $supplier, Survey $survey, array $quotas): void
    {
        $localizedOptionLabels = [];
        $questionRows = Question::where('project_id', $supplier->id)
            ->when(! empty($survey->language_id), fn ($q) => $q->where('language_id', $survey->language_id))
            ->when(! empty($survey->country_id), fn ($q) => $q->orderByRaw('CASE WHEN country_id = ? THEN 0 ELSE 1 END', [$survey->country_id]))
            ->get(['question_id', 'mapped_options']);

        foreach ($questionRows as $qRow) {
            $qKey = (string) $qRow->question_id;
            $mapped = $qRow->mapped_options ?? [];
            if (is_string($mapped)) {
                $mapped = json_decode($mapped, true) ?? [];
            }
            if (! is_array($mapped)) {
                continue;
            }
            foreach ($mapped as $k => $v) {
                if (is_array($v)) {
                    $code = trim((string) ($v['conditionCode'] ?? $v['AnswerCode'] ?? $v['optionId'] ?? $v['id'] ?? $v['code'] ?? $k));
                    $label = trim((string) ($v['option_text'] ?? $v['AnswerText'] ?? $v['text'] ?? $v['label'] ?? $v['option'] ?? ''));
                } else {
                    $code = trim((string) $k);
                    $label = trim((string) $v);
                }
                if ($code !== '' && $label !== '' && ! isset($localizedOptionLabels[$qKey][$code])) {
                    $localizedOptionLabels[$qKey][$code] = $label;
                }
            }
        }

        $syncedKeys = [];

        foreach ($quotas as $quota) {
            if (! is_array($quota)) {
                continue;
            }

            $outerRawQid = $quota['qualificationId'] ?? $quota['questionId'] ?? null;
            if ($outerRawQid === null && isset($quota['quotaId']) && ctype_digit((string) $quota['quotaId'])) {
                $outerRawQid = $quota['quotaId'];
            } elseif ($outerRawQid === null && isset($quota['id']) && ctype_digit((string) $quota['id'])) {
                $outerRawQid = $quota['id'];
            }
            $outerQuestionId = ($outerRawQid !== null && ctype_digit((string) $outerRawQid)) ? (int) $outerRawQid : 0;

            $quotaLabel = trim((string) ($quota['quotaName'] ?? $quota['name'] ?? $quota['title'] ?? ''));
            $conditionCode = trim((string) ($quota['conditionCode'] ?? $quota['optionId'] ?? ''));
            $requiredCount = (int) (
                $quota['requiredCount']
                ?? $quota['totalQuota']
                ?? $quota['total_quota_count']
                ?? $quota['quotaCount']
                ?? $quota['quota']
                ?? $quota['targetCount']
                ?? $quota['limit']
                ?? $quota['cap']
                ?? 0
            );
            $completedCount = (int) (
                $quota['completedCount']
                ?? $quota['completes']
                ?? $quota['completed']
                ?? $quota['currentCount']
                ?? $quota['total_qualification_count']
                ?? $quota['filledCount']
                ?? 0
            );
            $criteria = $quota['criteria'] ?? $quota['conditions'] ?? $quota['qualifications'] ?? [];

            if (! empty($criteria) && is_array($criteria)) {
                foreach ($criteria as $criterionKey => $criterion) {
                    if (! is_array($criterion)) {
                        $optionCode = trim((string) $criterion);
                        if ($optionCode === '') {
                            continue;
                        }
                        $optionText = $localizedOptionLabels[(string) $outerQuestionId][$optionCode]
                            ?? ($quotaLabel !== '' ? $quotaLabel : $optionCode);
                        $answerCode = Str::limit($optionCode, 255, '');

                        SurveyQuotaQualification::updateOrCreate(
                            [
                                'survey_id' => $survey->id,
                                'question_id' => $outerQuestionId,
                                'answer_code' => $answerCode,
                            ],
                            [
                                'project_id' => $supplier->id,
                                'answer_text' => Str::limit($optionText, 255, ''),
                                'total_qualification_count' => $completedCount,
                                'total_quota_count' => $requiredCount,
                            ]
                        );
                        $syncedKeys[] = $outerQuestionId . ':' . $answerCode;
                        continue;
                    }

                    $critRawQid = $criterion['qualificationId']
                        ?? $criterion['questionId']
                        ?? (ctype_digit((string) $criterionKey) ? (string) $criterionKey : null)
                        ?? $outerQuestionId;
                    $questionId = ($critRawQid !== null && ctype_digit((string) $critRawQid))
                        ? (int) $critRawQid
                        : $outerQuestionId;

                    $critRequired = (int) (
                        $criterion['requiredCount']
                        ?? $criterion['totalQuota']
                        ?? $criterion['total_quota_count']
                        ?? $criterion['quotaCount']
                        ?? $criterion['quota']
                        ?? $requiredCount
                    );
                    $critCompleted = (int) (
                        $criterion['completedCount']
                        ?? $criterion['completes']
                        ?? $criterion['completed']
                        ?? $criterion['currentCount']
                        ?? $criterion['total_qualification_count']
                        ?? $completedCount
                    );

                    $codes = $criterion['conditionCodes']
                        ?? $criterion['condition_codes']
                        ?? $criterion['options']
                        ?? $criterion['values']
                        ?? null;

                    if (is_string($codes)) {
                        $decodedCodes = json_decode($codes, true);
                        $codes = is_array($decodedCodes)
                            ? $decodedCodes
                            : array_filter(array_map('trim', explode(',', $codes)), fn ($v) => $v !== '');
                    }

                    if (is_array($codes) && ! empty($codes)) {
                        foreach ($codes as $codeItem) {
                            $optCode = is_array($codeItem)
                                ? trim((string) ($codeItem['conditionCode'] ?? $codeItem['optionId'] ?? $codeItem['code'] ?? $codeItem['value'] ?? $codeItem['id'] ?? ''))
                                : trim((string) $codeItem);
                            if ($optCode === '') {
                                continue;
                            }
                            $explicitText = is_array($codeItem)
                                ? trim((string) ($codeItem['conditionName'] ?? $codeItem['optionText'] ?? $codeItem['text'] ?? $codeItem['label'] ?? ''))
                                : '';
                            $optText = $explicitText !== ''
                                ? $explicitText
                                : ($localizedOptionLabels[(string) $questionId][$optCode]
                                    ?? ($quotaLabel !== '' ? $quotaLabel : $optCode));
                            $answerCode = Str::limit($optCode, 255, '');

                            SurveyQuotaQualification::updateOrCreate(
                                [
                                    'survey_id' => $survey->id,
                                    'question_id' => $questionId,
                                    'answer_code' => $answerCode,
                                ],
                                [
                                    'project_id' => $supplier->id,
                                    'answer_text' => Str::limit($optText, 255, ''),
                                    'total_qualification_count' => $critCompleted,
                                    'total_quota_count' => $critRequired,
                                ]
                            );
                            $syncedKeys[] = $questionId . ':' . $answerCode;
                        }
                        continue;
                    }

                    $optionId = trim((string) (
                        $criterion['optionId']
                        ?? $criterion['conditionCode']
                        ?? $criterion['code']
                        ?? $criterion['value']
                        ?? ''
                    ));

                    if ($optionId === '') {
                        $minVal = $criterion['from_range'] ?? $criterion['min'] ?? $criterion['minValue'] ?? null;
                        $maxVal = $criterion['to_range'] ?? $criterion['max'] ?? $criterion['maxValue'] ?? null;
                        if ($minVal !== null || $maxVal !== null) {
                            $optionId = trim((string) ($minVal ?? '') . '-' . (string) ($maxVal ?? ''), '-');
                        }
                    }

                    $answerCode = $optionId !== ''
                        ? $optionId
                        : ($conditionCode !== '' ? $conditionCode : ($quotaLabel !== '' ? $quotaLabel : 'quota'));
                    $answerCode = Str::limit($answerCode, 255, '');

                    $explicitOptionText = trim((string) (
                        $criterion['conditionName']
                        ?? $criterion['optionText']
                        ?? $criterion['option_text']
                        ?? $criterion['text']
                        ?? $criterion['label']
                        ?? ''
                    ));
                    $optionText = $explicitOptionText !== ''
                        ? $explicitOptionText
                        : ($localizedOptionLabels[(string) $questionId][$optionId]
                            ?? ($quotaLabel !== '' ? $quotaLabel : $answerCode));

                    SurveyQuotaQualification::updateOrCreate(
                        [
                            'survey_id' => $survey->id,
                            'question_id' => $questionId,
                            'answer_code' => $answerCode,
                        ],
                        [
                            'project_id' => $supplier->id,
                            'answer_text' => Str::limit($optionText, 255, ''),
                            'total_qualification_count' => $critCompleted,
                            'total_quota_count' => $critRequired,
                        ]
                    );
                    $syncedKeys[] = $questionId . ':' . $answerCode;
                }
            } else {
                $fallbackCode = $conditionCode !== ''
                    ? $conditionCode
                    : trim((string) ($quota['quotaId'] ?? $quota['id'] ?? ($quotaLabel !== '' ? $quotaLabel : 'quota')));
                $answerCode = Str::limit($fallbackCode !== '' ? $fallbackCode : 'quota', 255, '');
                $answerText = $quotaLabel !== ''
                    ? $quotaLabel
                    : ($localizedOptionLabels[(string) $outerQuestionId][$answerCode] ?? ($conditionCode !== '' ? $conditionCode : 'Quota'));

                SurveyQuotaQualification::updateOrCreate(
                    [
                        'survey_id' => $survey->id,
                        'question_id' => $outerQuestionId,
                        'answer_code' => $answerCode,
                    ],
                    [
                        'project_id' => $supplier->id,
                        'answer_text' => Str::limit($answerText, 255, ''),
                        'total_qualification_count' => $completedCount,
                        'total_quota_count' => $requiredCount,
                    ]
                );
                $syncedKeys[] = $outerQuestionId . ':' . $answerCode;
            }
        }

        if (! empty($syncedKeys)) {
            $existingRows = SurveyQuotaQualification::where('survey_id', $survey->id)
                ->where('project_id', $supplier->id)
                ->get(['id', 'question_id', 'answer_code']);

            $deleteIds = $existingRows
                ->filter(fn ($row) => ! in_array($row->question_id . ':' . $row->answer_code, $syncedKeys, true))
                ->pluck('id')
                ->all();

            if (! empty($deleteIds)) {
                SurveyQuotaQualification::whereIn('id', $deleteIds)->delete();
            }
        }
    }

    protected function resolveDeviceType(array $item): string
    {
        $devices = [];
        if (filter_var($item['isMobileAllowed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $devices[] = 'Mobile';
        }
        if (filter_var($item['isTabletAllowed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $devices[] = 'Tablet';
        }
        if (filter_var($item['isDesktopAllowed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $devices[] = 'Desktop';
        }

        if (empty($devices)) {
            return (string) ($item['deviceType'] ?? 'Desktop,Mobile');
        }

        return implode(',', $devices);
    }

    protected function normalizeStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'pause', 'paused', 'inactive', 'closed', 'close' => 'Pause',
            'test' => 'Test',
            default => 'Live',
        };
    }

    protected function errorResponse(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => $message,
            ], 500);
        }

        return view('survey.error_response', ['error' => $message]);
    }

    /** ***************************************** */

     public function audienceAlignLanguageSync(Request $request)
    {
        try {
            $supplier = Project::where('code', 'AA')->first();
            if (! $supplier) {
                return $this->aaError($request, 'Audience-Align (AA) project not found.');
            }

            $payload = $this->fetchWithRateLimit(
                $supplier,
                '/definitions/language',
                'aa_definitions_language_' . $supplier->id,
                'languages',
                $request->boolean('force', false)
            );
            $languages = collect($payload['languages'] ?? $payload['language'] ?? data_get($payload, 'data') ?? data_get($payload, 'result.data') ?? []);
            $createMissing = $request->boolean('create_missing', true);
            $updatedCount = 0;

            foreach ($languages as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $externalId = trim((string) ($item['Id'] ?? $item['language_id'] ?? $item['id'] ?? ''));
                $name = trim((string) ($item['languageName'] ?? $item['name'] ?? ''));
                $code = trim((string) ($item['languageCode'] ?? $item['code'] ?? $item['short_name'] ?? ''));

                if ($externalId === '' && $name === '' && $code === '') {
                    continue;
                }
              //  $resolvedExternalId = $externalId !== '' ? $externalId : ($code ?: $name);
                $languageModel = $this->matchExistingLanguage($supplier->id, $externalId, $name, $code);

                if (! $languageModel && $createMissing && ($name !== '' || $code !== '')) {
                    $baseName = trim(Str::before(trim((string) preg_replace('/\s*\(.*?\)\s*/', ' ', $name !== '' ? $name : $code)), ' - '));
                    $baseCode = Str::before(str_replace('_', '-', mb_strtolower($code !== '' ? $code : $baseName)), '-');

                    $languageModel = Language::create([
                        'name' => $baseName !== '' ? $baseName : $baseCode,
                        'short_name' => $baseCode !== '' ? $baseCode : Str::lower(Str::substr($baseName, 0, 2)),
                    ]);
                }

                ApiLanguage::updateOrCreate(
                    [
                        'api_id' => $supplier->id,
                        'api_language_id' => $externalId,
                    ],
                    [
                        'language_id' => $languageModel?->id,
                    ]
                );

                $updatedCount++;
            }

            $requestCount = $languages->count();
            $full_url = url()->full();
            $content = 'Audience-Align languages synced successfully.';

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $content,
                    'request_count' => $requestCount,
                    'updated_count' => $updatedCount,
                ]);
            }

            return view('survey.success_response', compact('updatedCount', 'requestCount', 'content', 'full_url'));
        } catch (\Throwable $th) {
            return $this->aaError($request, $th->getMessage());
        }
    }

    public function audienceAlignCountrySync(Request $request)
    {
        try {
            $supplier = Project::where('code', 'AA')->first();
            if (! $supplier) {
                return $this->aaError($request, 'Audience-Align (AA) project not found.');
            }

            $payload = $this->fetchWithRateLimit(
                $supplier,
                '/definitions/country',
                'aa_definitions_country_' . $supplier->id,
                'countries',
                $request->boolean('force', false)
            );
            $countries = collect($payload['countrys'] ?? $payload['countries'] ?? data_get($payload, 'data') ?? data_get($payload, 'result.data') ?? []);
            $createMissing = $request->boolean('create_missing', true);
            $updatedCount = 0;

            foreach ($countries as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $externalId = trim((string) ($item['Id'] ?? $item['country_id'] ?? $item['id'] ?? ''));
                $name = trim((string) ($item['countryName'] ?? $item['name'] ?? ''));
                $shortName = trim((string) ($item['countryCode'] ?? $item['short_name'] ?? $item['iso2'] ?? ''));
                $isoCode = trim((string) ($item['iso3'] ?? $item['iso_code'] ?? ''));

                if ($externalId === '' && $name === '' && $shortName === '') {
                    continue;
                }

               // $resolvedExternalId = $externalId !== '' ? $externalId : ($shortName ?: $name);
                $countryModel = $this->matchExistingCountry($supplier->id, $externalId, $name, $shortName, $isoCode);

                if (! $countryModel && $createMissing && $name !== '') {
                    $countryModel = Country::create([
                        'name' => $name,
                        'short_name' => $shortName !== '' ? Str::upper($shortName) : Str::upper(Str::substr($name, 0, 2)),
                        'iso_code' => $isoCode !== '' ? Str::upper($isoCode) : ($shortName !== '' ? Str::upper($shortName) : null),
                        'code' => $externalId !== '' ? $externalId : null,
                    ]);
                }

                ApiCountry::updateOrCreate(
                    [
                        'api_id' => $supplier->id,
                        'api_country_id' => $externalId,
                    ],
                    [
                        'country_id' => $countryModel?->id,
                    ]
                );

                $updatedCount++;
            }

            $requestCount = $countries->count();
            $full_url = url()->full();
            $content = 'Audience-Align countries synced successfully.';

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $content,
                    'request_count' => $requestCount,
                    'updated_count' => $updatedCount,
                ]);
            }

            return view('survey.success_response', compact('updatedCount', 'requestCount', 'content', 'full_url'));
        } catch (\Throwable $th) {
            return $this->aaError($request, $th->getMessage());
        }
    }

     protected function matchExistingCountry(int $projectId, string $externalId, string $name, string $shortName, string $isoCode): ?Country
    {
        $existingMap = ApiCountry::where('api_id', $projectId)
            ->where('api_country_id', $externalId)
            ->first();

        if ($existingMap?->country_id) {
            $mapped = Country::find((int) $existingMap->country_id);
            if ($mapped) {
                return $mapped;
            }
        }

        if ($shortName !== '') {
            $shortUpper = Str::upper($shortName);
            $candidates = match ($shortUpper) {
                'UK' => ['UK', 'GB'],
                'GB' => ['GB', 'UK'],
                default => [$shortUpper],
            };

            foreach ($candidates as $candidate) {
                $match = Country::whereRaw('UPPER(TRIM(short_name)) = ?', [$candidate])->first();
                if ($match) {
                    return $match;
                }
            }

            if (strlen($shortUpper) === 3) {
                $match = Country::whereRaw('UPPER(TRIM(iso_code)) = ?', [$shortUpper])->first();
                if ($match) {
                    return $match;
                }
            }
        }

        if ($isoCode !== '') {
            $match = Country::whereRaw('UPPER(TRIM(iso_code)) = ?', [Str::upper($isoCode)])->first();
            if ($match) {
                return $match;
            }
        }

        if ($name !== '') {
            $aliases = [
                'united states of america' => 'United States',
                'usa' => 'United States',
                'uk' => 'United Kingdom',
                'great britain' => 'United Kingdom',
                'russian federation' => 'Russia',
                'republic of korea' => 'South Korea',
                'viet nam' => 'Vietnam',
                'czechia' => 'Czech Republic',
            ];
            $withoutParens = trim((string) preg_replace('/\s*\(.*?\)\s*/', ' ', $name));
            $beforeComma = trim(Str::before($withoutParens, ','));
            $candidates = [$name, $withoutParens, $beforeComma];
            foreach ($candidates as $candidate) {
                $lower = mb_strtolower($candidate);
                if (isset($aliases[$lower])) {
                    $candidates[] = $aliases[$lower];
                }
            }

            foreach (array_unique(array_filter($candidates)) as $candidateName) {
                $match = Country::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($candidateName)])->first();
                if ($match) {
                    return $match;
                }
            }
        }

        if (ctype_digit($externalId)) {
            $byId = Country::find((int) $externalId);
            if ($byId) {
                $conflicts = ($shortName !== '' && $byId->short_name && Str::upper(trim($byId->short_name)) !== Str::upper($shortName))
                    || ($name !== '' && $byId->name && mb_strtolower(trim($byId->name)) !== mb_strtolower($name));
                if (! $conflicts) {
                    return $byId;
                }
            }
        }

        return null;
    }

    protected function matchExistingLanguage(int $projectId, string $externalId, string $name, string $code): ?Language
    {
        $existingMap = ApiLanguage::where('api_id', $projectId)
            ->where('api_language_id', $externalId)
            ->first();

        if ($existingMap?->language_id) {
            $mapped = Language::find((int) $existingMap->language_id);
            if ($mapped) {
                return $mapped;
            }
        }

        if ($code !== '') {
            $normalizedCode = str_replace('_', '-', mb_strtolower($code));
            $baseCode = Str::before($normalizedCode, '-');

            foreach (array_unique(array_filter([$normalizedCode, mb_strtolower($code), $baseCode])) as $candidateCode) {
                $match = Language::whereRaw('LOWER(TRIM(short_name)) = ?', [$candidateCode])->first();
                if ($match) {
                    return $match;
                }
            }
        }

        if ($name !== '') {
            $baseName = trim((string) preg_replace('/\s*\(.*?\)\s*/', ' ', $name));
            $baseName = trim(Str::before(Str::before($baseName, ' - '), ','));

            foreach (array_unique(array_filter([$name, $baseName])) as $candidateName) {
                $match = Language::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($candidateName)])->first();
                if ($match) {
                    return $match;
                }
            }
        }

        if (ctype_digit($externalId)) {
            $byId = Language::find((int) $externalId);
            if ($byId) {
                $baseCode = $code !== '' ? Str::before(str_replace('_', '-', mb_strtolower($code)), '-') : '';
                $conflicts = ($baseCode !== '' && $byId->short_name && mb_strtolower(trim($byId->short_name)) !== $baseCode)
                    || ($name !== '' && $byId->name && mb_strtolower(trim($byId->name)) !== mb_strtolower($name));
                if (! $conflicts) {
                    return $byId;
                }
            }
        }

        return null;
    }





    protected function aaError(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => $message,
            ], 500);
        }

        return view('survey.error_response', ['error' => $message]);
    }



    public function audienceAlignQualificationSync(Request $request)
    {
        try {
            $supplier = Project::where('code', 'AA')->first();
            if (! $supplier) {
                return $this->aaError($request, 'Audience-Align (AA) project not found.');
            }

            $query = array_filter([
                'countryId' => $request->input('countryId'),
                'languageId' => $request->input('languageId'),
            ], fn ($v) => $v !== null && $v !== '');

            $endpoint = '/definitions/qualification' . (! empty($query) ? '?' . http_build_query($query) : '');
            $cacheKey = 'aa_definitions_qualification_' . $supplier->id . '_' . md5(json_encode($query));

            $payload = $this->fetchWithRateLimit(
                $supplier,
                $endpoint,
                $cacheKey,
                'qualifications',
                $request->boolean('force', false)
            );
            $qualifications = collect($payload['qualifications'] ?? data_get($payload, 'data') ?? data_get($payload, 'result.data') ?? []);
            $requestCount = $qualifications->count();

            $perPage = max(1, min((int) $request->input('per_page', 100), 500));
            $page = max(1, (int) $request->input('page', 1));
            $paginatedRows = new LengthAwarePaginator(
                $qualifications->forPage($page, $perPage)->values(),
                $requestCount,
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->except('page')]
            );

            $countryMap = ApiCountry::where('api_id', $supplier->id)->pluck('country_id', 'api_country_id');
            $languageMap = ApiLanguage::where('api_id', $supplier->id)->pluck('language_id', 'api_language_id');

            $defaultCountryId = isset($query['countryId']) ? ($countryMap[(string) $query['countryId']] ?? null) : null;
            $defaultLanguageId = isset($query['languageId']) ? ($languageMap[(string) $query['languageId']] ?? null) : null;
            $syncedOnPage = 0;

            DB::transaction(function () use (
                $paginatedRows,
                $supplier,
                $countryMap,
                $languageMap,
                $defaultCountryId,
                $defaultLanguageId,
                &$syncedOnPage
            ) {
                foreach ($paginatedRows->items() as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $questionId = trim((string) ($item['qualificationId'] ?? $item['questionId'] ?? $item['id'] ?? ''));
                    if ($questionId === '') {
                        continue;
                    }

                    $extCountryId = trim((string) ($item['countryId'] ?? $item['country_id'] ?? ''));
                    $extLanguageId = trim((string) ($item['languageId'] ?? $item['language_id'] ?? ''));

                    $countryId = $extCountryId !== '' ? ($countryMap[$extCountryId] ?? null) : $defaultCountryId;
                    $languageId = $extLanguageId !== '' ? ($languageMap[$extLanguageId] ?? null) : $defaultLanguageId;

                    $conditions = $item['conditions'] ?? $item['criteria'] ?? $item['options'] ?? $item['answers'] ?? [];
                    $mappedOptions = [];
                    if (is_array($conditions)) {
                        foreach ($conditions as $index => $option) {
                            if (is_array($option)) {
                                $optKey = (string) ($option['conditionCode'] ?? $option['optionId'] ?? $option['id'] ?? $index);
                                $optText = (string) ($option['text'] ?? $option['optionText'] ?? $option['option_text'] ?? $option['label'] ?? $optKey);
                                $mappedOptions[$optKey] = [
                                    'option_text' => $optText,
                                    'conditionCode' => $optKey,
                                ];
                            } else {
                                $mappedOptions[(string) $index] = (string) $option;
                            }
                        }
                    }

                    $type = strtolower(trim((string) ($item['type'] ?? $item['questionType'] ?? 'SingleSelect')));
                    $controlTypeId = match ($type) {
                        'multiselect', 'multipunch', 'multi_select', 'checkbox', 'multi' => 4,
                        'range', 'numeric', 'number', 'integer' => 6,
                        'text', 'openend', 'open_end', 'string' => 2,
                        default => 1,
                    };

                    Question::updateOrCreate(
                        [
                            'project_id' => $supplier->id,
                            'question_id' => $questionId,
                            'language_id' => $languageId,
                        ],
                        [
                            'country_id' => $countryId,
                            'title' => $item['name'] ?? $item['qualificationName'] ?? null,
                            'question' => $item['title'] ?? $item['question'] ?? $item['questionText'] ?? $item['name'] ?? null,
                            'mapped_options' => $mappedOptions,
                            'control_type_id' => $controlTypeId,
                            'from_range' => $item['from_range'] ?? $item['min'] ?? null,
                            'to_range' => $item['to_range'] ?? $item['max'] ?? null,
                        ]
                    );

                    $syncedOnPage++;
                }
            });

            $updatedCount = Question::where('project_id', $supplier->id)->count();
            $content = 'Audience-Align qualifications synced successfully.';

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $content,
                    'request_count' => $requestCount,
                    'synced_on_page' => $syncedOnPage,
                    'updated_count' => $updatedCount,
                    'current_page' => $paginatedRows->currentPage(),
                    'last_page' => $paginatedRows->lastPage(),
                    'has_more_pages' => $paginatedRows->hasMorePages(),
                    'next_page_url' => $paginatedRows->nextPageUrl(),
                ]);
            }

            return view('survey.api_aa_response', [
                'updatedCount' => $updatedCount,
                'syncedOnPage' => $syncedOnPage,
                'requestCount' => $requestCount,
                'content' => $content,
                'paginator' => $paginatedRows,
                'supplierId' => $supplier->id,
            ]);
        } catch (\Throwable $th) {
            return $this->aaError($request, $th->getMessage());
        }
    }


}
