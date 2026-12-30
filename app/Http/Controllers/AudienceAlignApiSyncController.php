<?php

namespace App\Http\Controllers;

use App\Models\ApiCountry;
use App\Models\ApiLanguage;
use App\Models\Country;
use App\Models\Language;
use App\Models\Project;
use App\Models\Question;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Models\SurveyQuestionOption;
use App\Models\SurveyQuotaQualification;
use App\Services\AudienceAlignFeedSyncService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AudienceAlignApiSyncController extends Controller
{
    protected ?array $questionColumnNullable = null;

    /**
     * Sync Audience-Align surveys from GET {base_url}/surveys (with nested qualifications & quotas).
     */
    public function syncSurveys(Request $request)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return $this->errorResponse($request, 'Audience-Align Api (AAA) project not found.');
            }

            [$baseUrl, $token] = $this->resolveFeedCredentials($request, $supplier);

            $page = max(1, (int) $request->input('page', 1));
            $perPage = max(1, min((int) $request->input('per_page', 15), 100));

            $query = array_filter([
                'page' => $page,
                'per_page' => $perPage,
                'status' => $request->input('status'),
                'country_id' => $request->input('country_id'),
                'language_id' => $request->input('language_id'),
                'study_type_id' => $request->input('study_type_id'),
                'vertical_id' => $request->input('vertical_id'),
            ], fn ($v) => $v !== null && $v !== '');

            $payload = $this->fetchJson($baseUrl . '/surveys', $token, $query, $supplier);
            $token = trim((string) ($supplier->supplier_token ?: $token));

            $items = collect($payload['data'] ?? [])
                ->filter(fn ($item) => is_array($item) && trim((string) ($item['survey_id'] ?? '')) !== '')
                ->values();

            $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
            $currentPage = max(1, (int) ($meta['current_page'] ?? $page));
            $resolvedPerPage = max(1, (int) ($meta['per_page'] ?? $perPage));
            $lastPage = max(1, (int) ($meta['last_page'] ?? 1));
            $totalCount = max($items->count(), (int) ($meta['total'] ?? $items->count()));

            $paginator = new LengthAwarePaginator(
                $items,
                $totalCount,
                $resolvedPerPage,
                $currentPage,
                ['path' => $request->url(), 'query' => $request->except('page')]
            );

            $fetchSubResources = ! $request->boolean('skip_sub_resources', false);
            $surveyIdsOnPage = $items->map(fn ($item) => trim((string) $item['survey_id']))->unique()->values();
            $syncedOnPage = 0;

            foreach ($items as $item) {
                $surveyId = trim((string) ($item['survey_id'] ?? ''));
                if ($surveyId === '') {
                    continue;
                }

                $category = trim((string) (
                    data_get($item, 'vertical.name')
                    ?? data_get($item, 'vertical.title')
                    ?? ($item['vertical_name'] ?? 'Consumer')
                ));
                if ($category === '') {
                    $category = 'Consumer';
                }

                $piiCollection = filter_var($item['collect_pii'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    ? 'Yes'
                    : 'No';

                $quals = $fetchSubResources
                    ? $this->fetchSurveyEndpointData($baseUrl, $token, $surveyId, 'qualifications', $supplier)
                    : null;
                $quotas = $fetchSubResources
                    ? $this->fetchSurveyEndpointData($baseUrl, $token, $surveyId, 'quotas', $supplier)
                    : null;

                DB::transaction(function () use (
                    $supplier,
                    $item,
                    $surveyId,
                    $category,
                    $piiCollection,
                    $fetchSubResources,
                    $quals,
                    $quotas,
                    &$syncedOnPage
                ) {
                    $survey = Survey::updateOrCreate(
                        [
                            'project_id' => $item['survey_id'],
                            'api_project_id' => $supplier->id,
                        ],
                        [
                            'project_code' => $item['survey_code'] ?? $surveyId,
                            'project_name' => $item['survey_name'] ?? ($item['survey_code'] ?? $surveyId),
                            'country_id' => $item['country']['country_id'] ?? null,
                            'language_id' => $item['language']['language_id'] ?? null,
                            'category' => $category,
                            'currency' => $item['currency'] ?? 'USD',
                            'audience_type' => $item['audience_type'] ?? 'B2C',
                            'pii_collection' => $piiCollection,
                            'application_download' => 'No',
                            'facial_coding' => 'No',
                            'project_ir' => $item['ir'] ?? null,
                            'project_loi' => $item['loi'] ?? null,
                            'cpi' => $item['cpi'] ?? null,
                            'quota' => (int) ($item['completes_needed'] ?? 0),
                            'project_start_date' => $this->parseDateOrDefault($item['last_synced_at'] ?? null, now()->format('Y-m-d')),
                            'project_end_date' => $this->parseEndDate($item['survey_end_date'] ?? null, $item['survey_end_date_ms'] ?? null),
                            'live_url' => $item['live_link'] ?? null,
                            'test_url' => $item['test_link'] ?? ($item['live_link'] ?? null),
                            'status' => $this->normalizeStatus($item['status'] ?? 'Live'),
                            'device_type' => $this->resolveDeviceType($item),
                            'target_spec' =>null,
                            'updated_at' => $this->parseTimestampOrNow($item['updated_at'] ?? null),
                        ]
                    );

                    if ($fetchSubResources) {
                        if (is_array($quals)) {
                            $this->persistSurveyQualifications($supplier, $survey, $quals);
                        }

                        if (is_array($quotas)) {
                            $this->persistSurveyQuotas($supplier, $survey, $quotas);
                        }
                    }

                    $syncedOnPage++;
                });
            }

            // Only mark surveys absent from unfiltered full sync once all pages complete.
            if (! $request->filled('status') && ! $request->filled('country_id') && ! $request->filled('language_id')) {
                $seenCacheKey = 'aa_feed_seen_survey_ids_' . $supplier->id;
                $seenIds = $currentPage === 1 ? [] : Cache::get($seenCacheKey, []);
                $seenIds = array_values(array_unique(array_merge(
                    is_array($seenIds) ? $seenIds : [],
                    $surveyIdsOnPage->all()
                )));

                if ($currentPage >= $lastPage) {
                    Cache::forget($seenCacheKey);
                    Survey::where('api_project_id', $supplier->id)
                        ->when(! empty($seenIds), fn ($q) => $q->whereNotIn('project_id', $seenIds))
                        ->update(['status' => 'Pause']);
                } else {
                    Cache::put($seenCacheKey, $seenIds, now()->addMinutes(30));
                }
            }

            $updatedCount = Survey::where('api_project_id', $supplier->id)
                ->where('status', 'Live')
                ->count();

            $content = "Audience-Align surveys synced for page {$currentPage} of {$lastPage}.";

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $content,
                    'request_count' => $totalCount,
                    'synced_on_page' => $syncedOnPage,
                    'updated_count' => $updatedCount,
                    'per_page' => $paginator->perPage(),
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'has_more_pages' => $paginator->hasMorePages(),
                    'next_page_url' => $paginator->nextPageUrl(),
                ]);
            }

            return view('survey.api_aa_response', [
                'updatedCount' => $updatedCount,
                'syncedOnPage' => $syncedOnPage,
                'requestCount' => $totalCount,
                'content' => $content,
                'paginator' => $paginator,
                'supplierId' => $supplier->id,
            ]);
        } catch (\Throwable $th) {
            return $this->errorResponse($request, $th->getMessage());
        }
    }

    /**
     * Sync qualifications for one survey from GET {base_url}/surveys/{surveyId}/qualifications.
     */
    public function syncSurveyQualifications(Request $request, string $surveyId)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return response()->json(['status' => false, 'message' => 'Audience-Align (AA) project not found.'], 404);
            }

            [$baseUrl, $token] = $this->resolveFeedCredentials($request, $supplier);
            $payload = $this->fetchJson("{$baseUrl}/surveys/{$surveyId}/qualifications", $token, [], $supplier);
            $items = is_array($payload['data'] ?? null) ? $payload['data'] : [];

            $survey = Survey::where('project_id', $surveyId)
                ->where('api_project_id', $supplier->id)
                ->first();

            if (! $survey) {
                return response()->json([
                    'status' => false,
                    'message' => "Survey [{$surveyId}] not found locally. Please sync surveys first.",
                ], 404);
            }

            $syncedCount = 0;
            DB::transaction(function () use ($supplier, $survey, $items, &$syncedCount) {
                $syncedCount = $this->persistSurveyQualifications($supplier, $survey, $items);
            });

            return response()->json([
                'status' => true,
                'message' => 'Audience-Align survey qualifications synced successfully.',
                'survey_id' => $surveyId,
                'synced_count' => $syncedCount,
                'total' => data_get($payload, 'meta.total', count($items)),
                'data' => $items,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
        }
    }

    /**
     * Sync quotas for one survey from GET {base_url}/surveys/{surveyId}/quotas.
     */
    public function syncSurveyQuotas(Request $request, string $surveyId)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return response()->json(['status' => false, 'message' => 'Audience-Align (AA) project not found.'], 404);
            }

            [$baseUrl, $token] = $this->resolveFeedCredentials($request, $supplier);
            $payload = $this->fetchJson("{$baseUrl}/surveys/{$surveyId}/quotas", $token, [], $supplier);
            $items = is_array($payload['data'] ?? null) ? $payload['data'] : [];

            $survey = Survey::where('project_id', $surveyId)
                ->where('api_project_id', $supplier->id)
                ->first();

            if (! $survey) {
                return response()->json([
                    'status' => false,
                    'message' => "Survey [{$surveyId}] not found locally. Please sync surveys first.",
                ], 404);
            }

            $syncedCount = 0;
            DB::transaction(function () use ($supplier, $survey, $items, &$syncedCount) {
                $syncedCount = $this->persistSurveyQuotas($supplier, $survey, $items);
            });

            $displayItems = $survey->fresh(['surveyQuotaQualifications', 'supplier'])
                ->resolveQuotaQualificationDisplayItems()
                ->values();

            return response()->json([
                'status' => true,
                'message' => 'Audience-Align survey quotas synced successfully.',
                'survey_id' => $surveyId,
                'synced_count' => $syncedCount,
                'total' => data_get($payload, 'meta.total', count($items)),
                'items' => $displayItems,
                'data' => $items,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
        }
    }

    /**
     * Batch-sync qualifications across locally synced AA surveys with pagination.
     */
    public function syncAllQualifications(Request $request)
    {
        return $this->syncSubResourcesPaginated($request, 'qualifications');
    }

    /**
     * Batch-sync quotas across locally synced AA surveys with pagination.
     */
    public function syncAllQuotas(Request $request)
    {
        return $this->syncSubResourcesPaginated($request, 'quotas');
    }

    protected function syncSubResourcesPaginated(Request $request, string $resourceType)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return $this->errorResponse($request, 'Audience-Align (AA) project not found.');
            }

            [$baseUrl, $token] = $this->resolveFeedCredentials($request, $supplier);
            $perPage = max(1, min((int) $request->input('per_page', 10), 50));

            $surveys = Survey::where('api_project_id', $supplier->id)
                ->where('status', 'Live')
                ->orderBy('id')
                ->paginate($perPage)
                ->withQueryString();

            $syncedOnPage = 0;

            foreach ($surveys->items() as $survey) {
                $items = $this->fetchSurveyEndpointData($baseUrl, $token, (string) $survey->project_id, $resourceType, $supplier);
                if (! is_array($items)) {
                    continue;
                }

                DB::transaction(function () use ($supplier, $survey, $items, $resourceType, &$syncedOnPage) {
                    $syncedOnPage += $resourceType === 'qualifications'
                        ? $this->persistSurveyQualifications($supplier, $survey, $items)
                        : $this->persistSurveyQuotas($supplier, $survey, $items);
                });
            }

            $updatedCount = $resourceType === 'qualifications'
                ? Question::where('project_id', $supplier->id)->count()
                : SurveyQuotaQualification::where('project_id', $supplier->id)->count();

            $label = $resourceType === 'qualifications' ? 'qualifications' : 'quotas';
            $content = "Audience-Align survey {$label} synced for page {$surveys->currentPage()} of {$surveys->lastPage()}.";

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $content,
                    'request_count' => $surveys->total(),
                    'synced_on_page' => $syncedOnPage,
                    'updated_count' => $updatedCount,
                    'current_page' => $surveys->currentPage(),
                    'last_page' => $surveys->lastPage(),
                    'has_more_pages' => $surveys->hasMorePages(),
                    'next_page_url' => $surveys->nextPageUrl(),
                ]);
            }

            return view('survey.api_aa_response', [
                'updatedCount' => $updatedCount,
                'syncedOnPage' => $syncedOnPage,
                'requestCount' => $surveys->total(),
                'content' => $content,
                'paginator' => $surveys,
                'supplierId' => $supplier->id,
            ]);
        } catch (\Throwable $th) {
            return $this->errorResponse($request, $th->getMessage());
        }
    }

    protected function resolveSupplier(Request $request): ?Project
    {
        if ($request->filled('supplier_id')) {
            return Project::findOrFail($request->integer('supplier_id'));
        }

        return Project::where('code', 'AAA')->first();
    }

    protected function feedSyncService(): AudienceAlignFeedSyncService
    {
        return app(AudienceAlignFeedSyncService::class);
    }

    protected function resolveFeedCredentials(Request $request, Project $supplier): array
    {
        return $this->feedSyncService()->resolveFeedCredentials($supplier);
    }

    protected function fetchJson(string $url, string $token, array $query = []): array
    {
        $response = Http::timeout(45)
            ->acceptJson()
            ->withToken($token)
            ->get($url, $query);

        $statusCode = $response->status();

        $payload = $response->json() ?? [];

        $responseMessage = trim((string) (
            $payload['message'] ?? ''
        ));

        // Handle unauthorized response
        if (
            $statusCode === 401 ||
            strcasecmp($responseMessage, 'Unauthenticated.') === 0
        ) {
            throw new \RuntimeException(
                "Audience-Align Feed API failed (HTTP {$statusCode}): Unauthenticated. Please configure a valid API token before retrying sync."
            );
        }

        // Handle HTTP errors
        if (! $response->successful()) {
            $detail = $payload['message']
                ?? $payload['error']
                ?? $response->body();

            throw new \RuntimeException(
                "Audience-Align Feed API failed (HTTP {$statusCode}): {$detail}"
            );
        }

        // Handle API status=false
        if (
            isset($payload['status']) &&
            $payload['status'] === false
        ) {
            throw new \RuntimeException(
                (string) ($payload['message'] ?? 'Audience-Align Feed API returned status=false.')
            );
        }

        return is_array($payload) ? $payload : [];
    }

    // protected function fetchJson(string $url, string $token, array $query = [], ?Project $supplier = null, bool $retryOnUnauthorized = true): array
    // {
    //     $response = Http::timeout(45)
    //         ->acceptJson()
    //         ->withToken($token)
    //         ->get($url, $query);

    //     $responseMessage = trim((string) $response->json('message'));
    //     $isUnauthenticated = $response->status() === 401
    //         || strcasecmp($responseMessage, 'Unauthenticated.') === 0;

    //     if ($isUnauthenticated && $retryOnUnauthorized && $supplier !== null) {
    //         $freshToken = $this->feedSyncService()->refreshTokenFromLogin($supplier);

    //         return $this->fetchJson($url, $freshToken, $query, $supplier, false);
    //     }

    //     if (! $response->successful()) {
    //         $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());
    //         throw new \RuntimeException("Audience-Align Feed API failed (HTTP {$response->status()}): {$detail}");
    //     }

    //     $payload = $response->json() ?? [];
    //     if (isset($payload['status']) && $payload['status'] === false) {
    //         $payloadMessage = trim((string) ($payload['message'] ?? ''));
    //         if (strcasecmp($payloadMessage, 'Unauthenticated.') === 0 && $retryOnUnauthorized && $supplier !== null) {
    //             $freshToken = $this->feedSyncService()->refreshTokenFromLogin($supplier);

    //             return $this->fetchJson($url, $freshToken, $query, $supplier, false);
    //         }

    //         throw new \RuntimeException((string) ($payload['message'] ?? 'Audience-Align Feed API returned status=false.'));
    //     }

    //     return is_array($payload) ? $payload : [];
    // }

    /**
     * Authenticate against POST {base_url}/login and store token in $supplier->supplier_token (AAA by default).
     */
    public function loginAndSetToken(Request $request)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                if ($request->expectsJson()) {
                    return response()->json(['status' => false, 'message' => 'Audience-Align Api (AAA) project not found.'], 404);
                }

                return $this->errorResponse($request, 'Audience-Align Api (AAA) project not found.');
            }

            $email = $request->filled('email') ? (string) $request->input('email') : null;
            $password = $request->filled('password') ? (string) $request->input('password') : null;

            $this->feedSyncService()->refreshTokenFromLogin($supplier, $email, $password);

            $message = "Audience-Align token refreshed and saved for project [{$supplier->code}].";

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $message,
                    'supplier_id' => $supplier->id,
                    'code' => $supplier->code,
                    'token_updated' => true,
                ]);
            }

            return view('survey.success_response', [
                'updatedCount' => 1,
                'requestCount' => 1,
                'content' => $message,
            ]);
        } catch (\Throwable $th) {
            return $this->errorResponse($request, $th->getMessage());
        }
    }

    protected function fetchSurveyEndpointData(string $baseUrl, string &$token, string $surveyId, string $resourceType, ?Project $supplier = null, bool $retryOnUnauthorized = true): ?array
    {
        try {
            $response = Http::timeout(30)
                ->acceptJson()
                ->withToken($token)
                ->get("{$baseUrl}/surveys/{$surveyId}/{$resourceType}");

            $responseMessage = trim((string) $response->json('message'));
            $isUnauthenticated = $response->status() === 401
                || strcasecmp($responseMessage, 'Unauthenticated.') === 0
                || ($response->json('status') === false && strcasecmp($responseMessage, 'Unauthenticated.') === 0);

            if ($isUnauthenticated && $retryOnUnauthorized && $supplier !== null) {
                $token = $this->feedSyncService()->refreshTokenFromLogin($supplier);

                return $this->fetchSurveyEndpointData($baseUrl, $token, $surveyId, $resourceType, $supplier, false);
            }

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json('data');

            return is_array($data) ? $data : null;
        } catch (\Throwable $th) {
            return null;
        }
    }


    protected function persistSurveyQualifications(Project $supplier, Survey $survey, array $qualifications): int
    {
        $syncedCount = 0;
        $syncedQuestionIds = [];
        $hasSurveyQuestionIdCol = Schema::hasColumn('survey_question_options', 'survey_question_id');

        foreach ($qualifications as $qualification) {
            if (! is_array($qualification)) {
                continue;
            }

            $status = strtolower(trim((string) ($qualification['status'] ?? 'active')));
            if ($status !== '' && $status !== 'active') {
                continue;
            }

            $questionId = trim((string) ($qualification['qualification_id'] ?? $qualification['question_id'] ?? ''));
            if ($questionId === '') {
                continue;
            }

            $syncedQuestionIds[] = $questionId;

            $surveyQuestion = $survey->surveyQuestions()->updateOrCreate(
                ['question_id' => $questionId],
                []
            );

            $mappedOptions = [];
            $selectedOptions = [];
            $fromRange = null;
            $toRange = null;

            $rangeSets = $qualification['range_sets'] ?? [];
            if (is_array($rangeSets) && ! empty($rangeSets)) {
                foreach ($rangeSets as $range) {
                    if (! is_array($range)) {
                        continue;
                    }
                    $from = $range['from'] ?? $range['min'] ?? null;
                    $to = $range['to'] ?? $range['max'] ?? null;
                    if ($from !== null && ($fromRange === null || $from < $fromRange)) {
                        $fromRange = $from;
                    }
                    if ($to !== null && ($toRange === null || $to > $toRange)) {
                        $toRange = $to;
                    }
                    $rangeText = trim((string) ($from ?? '') . '-' . (string) ($to ?? ''), '-');
                    if ($rangeText !== '') {
                        $selectedOptions[$rangeText] = [
                            'code' => $rangeText,
                            'text' => $rangeText,
                        ];
                        $mappedOptions[$rangeText] = [
                            'option_text' => $rangeText,
                            'conditionCode' => $rangeText,
                        ];
                    }
                }
            }

            $conditions = $qualification['conditions'] ?? [];
            if (is_array($conditions) && ! empty($conditions)) {
                $hasValidTrue = collect($conditions)->contains(
                    fn ($c) => is_array($c) && array_key_exists('validCondition', $c) && $c['validCondition'] === true
                );

                foreach ($conditions as $index => $condition) {
                    if (! is_array($condition)) {
                        $code = trim((string) $condition);
                        if ($code === '') {
                            continue;
                        }
                        $mappedOptions[$code] = [
                            'option_text' => $code,
                            'conditionCode' => $code,
                        ];
                        $selectedOptions[$code] = [
                            'code' => $code,
                            'text' => $code,
                        ];
                        continue;
                    }

                    $code = trim((string) ($condition['conditionCode'] ?? $condition['optionId'] ?? $condition['id'] ?? $index));
                    if ($code === '') {
                        continue;
                    }
                    $text = trim((string) ($condition['conditionName'] ?? $condition['text'] ?? $condition['optionText'] ?? $code));

                    $mappedOptions[$code] = [
                        'option_text' => $text !== '' ? $text : $code,
                        'conditionCode' => $code,
                    ];

                    $isValid = ! $hasValidTrue || ! array_key_exists('validCondition', $condition) || filter_var($condition['validCondition'], FILTER_VALIDATE_BOOLEAN);
                    if ($isValid) {
                        $selectedOptions[$code] = [
                            'code' => $code,
                            'text' => $text !== '' ? $text : $code,
                        ];
                    }
                }
            }

            $zipCodes = $qualification['zip_codes'] ?? [];
            if (is_array($zipCodes) && ! empty($zipCodes)) {
                foreach ($zipCodes as $zip) {
                    $zipCode = trim((string) $zip);
                    if ($zipCode === '') {
                        continue;
                    }
                    $mappedOptions[$zipCode] = [
                        'option_text' => $zipCode,
                        'conditionCode' => $zipCode,
                    ];
                    $selectedOptions[$zipCode] = [
                        'code' => $zipCode,
                        'text' => $zipCode,
                    ];
                }
            }

            if ($hasSurveyQuestionIdCol) {
                $optionCodes = array_keys($selectedOptions);
                if (! empty($optionCodes)) {
                    SurveyQuestionOption::where('survey_question_id', $surveyQuestion->id)
                        ->where('question_id', $questionId)
                        ->whereNotIn('option', $optionCodes)
                        ->delete();

                    $upsertRows = [];
                    foreach ($selectedOptions as $opt) {
                        $upsertRows[] = [
                            'survey_question_id' => $surveyQuestion->id,
                            'question_id' => $questionId,
                            'option' => Str::limit($opt['code'], 255, ''),
                            'option_text' => Str::limit($opt['text'], 255, ''),
                            'option_quota' => 0,
                        ];
                    }

                    SurveyQuestionOption::upsert(
                        $upsertRows,
                        ['survey_question_id', 'option'],
                        ['option_text']
                    );
                } else {
                    SurveyQuestionOption::where('survey_question_id', $surveyQuestion->id)
                        ->where('question_id', $questionId)
                        ->delete();
                }
            }

            $controlTypeId = $this->resolveControlTypeId((string) ($qualification['question_type'] ?? ''));

            if ($this->canPersistQuestionWithIds($survey->language_id, $survey->country_id)) {
                $existingQuestion = Question::where('project_id', $supplier->id)
                    ->where('question_id', $questionId)
                    ->where('language_id', $survey->language_id)
                    ->first();

                $finalMappedOptions = ! empty($mappedOptions)
                    ? $mappedOptions
                    : ($existingQuestion?->mapped_options ?? []);

                Question::updateOrCreate(
                    [
                        'project_id' => $supplier->id,
                        'question_id' => $questionId,
                        'language_id' => $survey->language_id,
                    ],
                    [
                        'country_id' => $survey->country_id,
                        'title' => $qualification['name'] ?? $existingQuestion?->title,
                        'question' => $qualification['question_text'] ?? $qualification['name'] ?? $existingQuestion?->question,
                        'mapped_options' => $finalMappedOptions,
                        'control_type_id' => $controlTypeId,
                        'from_range' => $fromRange ?? $existingQuestion?->from_range,
                        'to_range' => $toRange ?? $existingQuestion?->to_range,
                    ]
                );
            }

            $syncedCount++;
        }

        if (! empty($syncedQuestionIds)) {
            $staleIds = $survey->surveyQuestions()
                ->whereNotIn('question_id', $syncedQuestionIds)
                ->pluck('id')
                ->all();

            if (! empty($staleIds)) {
                if ($hasSurveyQuestionIdCol) {
                    SurveyQuestionOption::whereIn('survey_question_id', $staleIds)->delete();
                }
                SurveyQuestion::whereIn('id', $staleIds)->delete();
            }
        }

        return $syncedCount;
    }

    protected function persistSurveyQuotas(Project $supplier, Survey $survey, array $quotas): int
    {
        $localizedLabels = [];
        $questionRows = Question::where('project_id', $supplier->id)
            ->when(! empty($survey->language_id), fn ($q) => $q->where('language_id', $survey->language_id))
            ->get(['question_id', 'mapped_options']);

        foreach ($questionRows as $qRow) {
            $mapped = $qRow->mapped_options ?? [];
            if (is_string($mapped)) {
                $mapped = json_decode($mapped, true) ?? [];
            }
            if (! is_array($mapped)) {
                continue;
            }
            foreach ($mapped as $k => $v) {
                if (is_array($v)) {
                    $code = trim((string) ($v['conditionCode'] ?? $v['AnswerCode'] ?? $v['optionId'] ?? $v['id'] ?? $k));
                    $label = trim((string) ($v['option_text'] ?? $v['AnswerText'] ?? $v['text'] ?? $v['label'] ?? ''));
                } else {
                    $code = trim((string) $k);
                    $label = trim((string) $v);
                }
                if ($code !== '' && $label !== '') {
                    $localizedLabels[(string) $qRow->question_id][$code] = $label;
                }
            }
        }

        $hasSurveyQuestionIdCol = Schema::hasColumn('survey_question_options', 'survey_question_id');
        $surveyQuestionIdsByQid = $survey->surveyQuestions()->pluck('id', 'question_id');

        $syncedCount = 0;
        $syncedKeys = [];

        foreach ($quotas as $quotaGroup) {
            if (! is_array($quotaGroup)) {
                continue;
            }

            $rawQuestionId = $quotaGroup['qualification_id'] ?? $quotaGroup['question_id'] ?? null;
            if ($rawQuestionId === null || $rawQuestionId === '' || ! ctype_digit((string) $rawQuestionId)) {
                continue;
            }

            $questionId = (int) $rawQuestionId;
            $criteria = $quotaGroup['criteria'] ?? [];
            if (! is_array($criteria) || empty($criteria)) {
                continue;
            }

            foreach ($criteria as $criterion) {
                if (! is_array($criterion)) {
                    continue;
                }

                $conditionCode = trim((string) ($criterion['conditionCode'] ?? $criterion['optionId'] ?? $criterion['code'] ?? ''));
                if ($conditionCode === '') {
                    continue;
                }

                $requiredCount = (int) ($criterion['requiredCount'] ?? $criterion['totalQuota'] ?? 0);
                $remainingCount = isset($criterion['remainingCount']) ? (int) $criterion['remainingCount'] : null;
                $completedCount = isset($criterion['completedCount'])
                    ? (int) $criterion['completedCount']
                    : ($remainingCount !== null ? max(0, $requiredCount - $remainingCount) : 0);

                $explicitText = trim((string) ($criterion['conditionName'] ?? $criterion['optionText'] ?? $criterion['text'] ?? ''));
                $answerText = $explicitText !== ''
                    ? $explicitText
                    : ($localizedLabels[(string) $questionId][$conditionCode] ?? $conditionCode);

                $answerCode = Str::limit($conditionCode, 255, '');

                SurveyQuotaQualification::updateOrCreate(
                    [
                        'survey_id' => $survey->id,
                        'question_id' => $questionId,
                        'answer_code' => $answerCode,
                    ],
                    [
                        'project_id' => $supplier->id,
                        'answer_text' => Str::limit($answerText, 255, ''),
                        'total_qualification_count' => $completedCount,
                        'total_quota_count' => $requiredCount,
                    ]
                );

                if ($hasSurveyQuestionIdCol && isset($surveyQuestionIdsByQid[(string) $questionId])) {
                    SurveyQuestionOption::where('survey_question_id', $surveyQuestionIdsByQid[(string) $questionId])
                        ->where('question_id', (string) $questionId)
                        ->where('option', $answerCode)
                        ->update(['option_quota' => $requiredCount]);
                }

                $syncedKeys[] = $questionId . ':' . $answerCode;
                $syncedCount++;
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

        return $syncedCount;
    }

    protected function resolveControlTypeId(string $questionType): int
    {
        $lower = strtolower(trim($questionType));

        if (str_contains($lower, 'multi')) {
            return 4;
        }
        if (str_contains($lower, 'numeric') || str_contains($lower, 'range') || str_contains($lower, 'integer')) {
            return 6;
        }
        if (str_contains($lower, 'text') || str_contains($lower, 'open')) {
            return 2;
        }

        return 1;
    }

    protected function resolveDeviceType(array $item): string
    {
        $devices = [];
        if (filter_var($item['is_mobile_allowed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $devices[] = 'Mobile';
        }
        if (filter_var($item['is_tablet_allowed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $devices[] = 'Tablet';
        }
        if (filter_var($item['is_desktop_allowed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $devices[] = 'Desktop';
        }

        return empty($devices) ? 'Desktop,Mobile' : implode(',', $devices);
    }

    protected function normalizeStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'pause', 'paused', 'inactive', 'closed', 'close' => 'Pause',
            'test' => 'Test',
            default => 'Live',
        };
    }

    protected function parseDateOrDefault($value, ?string $default): ?string
    {
        if (empty($value)) {
            return $default;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable $th) {
            return $default;
        }
    }

    protected function parseEndDate($isoValue, $msValue): ?string
    {
        if (! empty($isoValue)) {
            return $this->parseDateOrDefault($isoValue, null);
        }

        if ($msValue !== null && is_numeric($msValue)) {
            try {
                return Carbon::createFromTimestampMs((int) $msValue)->format('Y-m-d');
            } catch (\Throwable $th) {
                return null;
            }
        }

        return null;
    }

    protected function parseTimestampOrNow($value): Carbon
    {
        if (empty($value)) {
            return now();
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $th) {
            return now();
        }
    }

    protected function canPersistQuestionWithIds(?int $languageId, ?int $countryId): bool
    {
        if ($languageId !== null && $countryId !== null) {
            return true;
        }

        if ($this->questionColumnNullable === null) {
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

            $this->questionColumnNullable = $result;
        }

        if ($languageId === null && ! ($this->questionColumnNullable['language_id'] ?? true)) {
            return false;
        }

        if ($countryId === null && ! ($this->questionColumnNullable['country_id'] ?? true)) {
            return false;
        }

        return true;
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
}
