<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Question;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Models\SurveyQuestionOption;
use App\Models\SurveyQuotaQualification;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AudienceAlignFeedSyncService
{
    protected ?array $questionColumnNullable = null;

    public function resolveSupplier(?int $supplierId = null): ?Project
    {
        if ($supplierId !== null) {
            return Project::findOrFail($supplierId);
        }

        return Project::where('code', 'AAA')->first()
            ?? Project::where('code', 'AA')->first();
    }

    public function resolveFeedCredentials(Project $supplier): array
    {
        $configuredBaseUrl = rtrim((string) ($supplier->url ?: config('services.gmro_aa.base_url')), '/');
        if ($configuredBaseUrl === '') {
            throw new \RuntimeException('Audience-Align Feed API base URL is not configured.');
        }

        $configuredToken = trim((string) $supplier->supplier_token);
        if ($configuredToken === '') {
            $email = trim((string) config('services.gmro_aa.email'));
            $password = (string) config('services.gmro_aa.password');

            if ($email !== '' && $password !== '') {
                $configuredToken = $this->refreshTokenFromLogin($supplier, $email, $password);
            } else {
                $configuredToken = trim((string) config('services.gmro_aa.token'));
            }
        }

        if ($configuredToken === '') {
            throw new \RuntimeException('Audience-Align Feed API Bearer token is not configured.');
        }

        return [$configuredBaseUrl, $configuredToken];
    }

    /**
     * Authenticate against POST {base_url}/login and store the returned token in $supplier->supplier_token.
     */
    public function refreshTokenFromLogin(Project $supplier, ?string $email = null, ?string $password = null): string
    {
        $baseUrl = rtrim((string) ($supplier->url ?: config('services.gmro_aa.base_url')), '/');
        $loginEmail = trim((string) ($email ?? config('services.gmro_aa.email')));
        $loginPassword = (string) ($password ?? config('services.gmro_aa.password'));

        if ($baseUrl === '' || $loginEmail === '' || $loginPassword === '') {
            throw new \RuntimeException('Login URL, email, or password is not configured for token refresh.');
        }

        $response = Http::timeout(30)
            ->acceptJson()
            ->asMultipart()
            ->post("{$baseUrl}/login", [
                'email' => $loginEmail,
                'password' => $loginPassword,
            ]);

        if (! $response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());
            throw new \RuntimeException("Audience-Align login failed (HTTP {$response->status()}): {$detail}");
        }

        $payload = $response->json() ?? [];
        if (isset($payload['status']) && $payload['status'] === false) {
            throw new \RuntimeException((string) ($payload['message'] ?? 'Audience-Align login returned status=false.'));
        }

        $newToken = $payload['token']
            ?? $payload['access_token']
            ?? data_get($payload, 'data.token')
            ?? data_get($payload, 'data.access_token')
            ?? data_get($payload, 'data.plainTextToken')
            ?? data_get($payload, 'result.token')
            ?? data_get($payload, 'result.access_token');

        if (! is_string($newToken) || trim($newToken) === '') {
            throw new \RuntimeException('Audience-Align login response did not include a token.');
        }

        $newToken = trim($newToken);
        $supplier->update(['supplier_token' => $newToken]);
        $supplier->supplier_token = $newToken;

        return $newToken;
    }

    public function fetchJson(string $url, string $token, array $query = [], ?Project $supplier = null, bool $retryOnUnauthorized = true): array
    {
        $response = Http::timeout(45)
            ->retry(2, 200, throw: false)
            ->acceptJson()
            ->withToken($token)
            ->get($url, $query);

        if ($response->status() === 401 && $retryOnUnauthorized && $supplier !== null) {
            $freshToken = $this->refreshTokenFromLogin($supplier);

            return $this->fetchJson($url, $freshToken, $query, $supplier, false);
        }

        if (! $response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());
            throw new \RuntimeException("Audience-Align Feed API failed (HTTP {$response->status()}): {$detail}");
        }

        $payload = $response->json() ?? [];
        if (isset($payload['status']) && $payload['status'] === false) {
            throw new \RuntimeException((string) ($payload['message'] ?? 'Audience-Align Feed API returned status=false.'));
        }

        return is_array($payload) ? $payload : [];
    }

    public function fetchSurveyEndpointData(string $baseUrl, string $token, string $surveyId, string $resourceType): ?array
    {
        try {
            $response = Http::timeout(30)
                ->retry(1, 150, throw: false)
                ->acceptJson()
                ->withToken($token)
                ->get("{$baseUrl}/surveys/{$surveyId}/{$resourceType}");

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json('data');

            return is_array($data) ? $data : null;
        } catch (\Throwable $th) {
            return null;
        }
    }

    public function syncSurveysPage(
        Project $supplier,
        int $page = 1,
        int $perPage = 15,
        array $filters = [],
        bool $fetchSubResources = true
    ): array {
        [$baseUrl, $token] = $this->resolveFeedCredentials($supplier);

        $query = array_merge(
            array_filter($filters, fn ($v) => $v !== null && $v !== ''),
            ['page' => $page, 'per_page' => $perPage]
        );

        $payload = $this->fetchJson("{$baseUrl}/surveys", $token, $query, $supplier);
        $token = trim((string) ($supplier->supplier_token ?: $token));

        $items = collect($payload['data'] ?? [])
            ->filter(fn ($item) => is_array($item) && trim((string) ($item['survey_id'] ?? '')) !== '')
            ->values();

        $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
        $currentPage = max(1, (int) ($meta['current_page'] ?? $page));
        $resolvedPerPage = max(1, (int) ($meta['per_page'] ?? $perPage));
        $lastPage = max(1, (int) ($meta['last_page'] ?? 1));
        $totalCount = max($items->count(), (int) ($meta['total'] ?? $items->count()));

        $surveyIds = $items->map(fn ($item) => trim((string) $item['survey_id']))->unique()->values();
        $subResources = $fetchSubResources && $surveyIds->isNotEmpty()
            ? $this->fetchSubResourcesPooled($baseUrl, $token, $surveyIds)
            : ['qualifications' => [], 'quotas' => []];

        $syncedOnPage = 0;

        foreach ($items as $item) {
            $surveyId = trim((string) $item['survey_id']);
            if ($surveyId === '') {
                continue;
            }

            $quals = $subResources['qualifications'][$surveyId] ?? null;
            $quotas = $subResources['quotas'][$surveyId] ?? null;

            DB::transaction(function () use (
                $supplier,
                $item,
                $surveyId,
                $fetchSubResources,
                $quals,
                $quotas,
                &$syncedOnPage
            ) {
                $survey = $this->upsertSurvey($supplier, $item);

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

        return [
            'items' => $items,
            'survey_ids' => $surveyIds->all(),
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'per_page' => $resolvedPerPage,
            'total' => $totalCount,
            'synced_on_page' => $syncedOnPage,
        ];
    }

    public function syncAllPages(
        Project $supplier,
        int $perPage = 15,
        array $filters = [],
        bool $fetchSubResources = true,
        ?callable $onPageSynced = null
    ): array {
        $page = 1;
        $lastPage = 1;
        $totalSynced = 0;
        $totalCount = 0;
        $allSurveyIds = [];

        do {
            $result = $this->syncSurveysPage($supplier, $page, $perPage, $filters, $fetchSubResources);
            $lastPage = $result['last_page'];
            $totalCount = $result['total'];
            $totalSynced += $result['synced_on_page'];
            $allSurveyIds = array_merge($allSurveyIds, $result['survey_ids']);

            if ($onPageSynced) {
                $onPageSynced($result);
            }

            $page++;
        } while ($page <= $lastPage);

        $uniqueIds = array_values(array_unique($allSurveyIds));
        if (empty($filters)) {
            $this->pauseUnseenSurveys($supplier->id, $uniqueIds);
        }

        return [
            'pages_processed' => $lastPage,
            'total_synced' => $totalSynced,
            'total_count' => $totalCount,
            'survey_ids' => $uniqueIds,
        ];
    }

    public function pauseUnseenSurveys(int $supplierId, array $seenSurveyIds): int
    {
        return Survey::where('api_project_id', $supplierId)
            ->when(! empty($seenSurveyIds), fn ($q) => $q->whereNotIn('project_id', $seenSurveyIds))
            ->update(['status' => 'Pause']);
    }

    public function fetchSingleSubResourceBatch(string $baseUrl, string $token, $surveyIds, string $resourceType): array
    {
        $results = [];

        foreach (collect($surveyIds)->chunk(10) as $chunkIds) {
            $responses = Http::pool(function (Pool $pool) use ($baseUrl, $token, $chunkIds, $resourceType) {
                foreach ($chunkIds as $surveyId) {
                    $pool->as((string) $surveyId)
                        ->timeout(30)
                        ->acceptJson()
                        ->withToken($token)
                        ->get("{$baseUrl}/surveys/{$surveyId}/{$resourceType}");
                }
            });

            foreach ($chunkIds as $surveyId) {
                $id = (string) $surveyId;
                $resp = $responses[$id] ?? null;

                if ($resp instanceof Response && $resp->successful()) {
                    $data = $resp->json('data');
                    if (is_array($data)) {
                        $results[$id] = $data;
                        continue;
                    }
                }

                // Fallback to direct call if pooled attempt failed transiently
                $fallback = $this->fetchSurveyEndpointData($baseUrl, $token, $id, $resourceType);
                if (is_array($fallback)) {
                    $results[$id] = $fallback;
                }
            }
        }

        return $results;
    }

    protected function fetchSubResourcesPooled(string $baseUrl, string $token, $surveyIds): array
    {
        $qualifications = [];
        $quotas = [];

        foreach (collect($surveyIds)->chunk(10) as $chunkIds) {
            $responses = Http::pool(function (Pool $pool) use ($baseUrl, $token, $chunkIds) {
                foreach ($chunkIds as $surveyId) {
                    $pool->as("qual_{$surveyId}")
                        ->timeout(30)
                        ->acceptJson()
                        ->withToken($token)
                        ->get("{$baseUrl}/surveys/{$surveyId}/qualifications");

                    $pool->as("quota_{$surveyId}")
                        ->timeout(30)
                        ->acceptJson()
                        ->withToken($token)
                        ->get("{$baseUrl}/surveys/{$surveyId}/quotas");
                }
            });

            foreach ($chunkIds as $surveyId) {
                $id = (string) $surveyId;

                $qualResp = $responses["qual_{$id}"] ?? null;
                if ($qualResp instanceof Response && $qualResp->successful() && is_array($qualResp->json('data'))) {
                    $qualifications[$id] = $qualResp->json('data');
                } else {
                    $fallbackQual = $this->fetchSurveyEndpointData($baseUrl, $token, $id, 'qualifications');
                    if (is_array($fallbackQual)) {
                        $qualifications[$id] = $fallbackQual;
                    }
                }

                $quotaResp = $responses["quota_{$id}"] ?? null;
                if ($quotaResp instanceof Response && $quotaResp->successful() && is_array($quotaResp->json('data'))) {
                    $quotas[$id] = $quotaResp->json('data');
                } else {
                    $fallbackQuota = $this->fetchSurveyEndpointData($baseUrl, $token, $id, 'quotas');
                    if (is_array($fallbackQuota)) {
                        $quotas[$id] = $fallbackQuota;
                    }
                }
            }
        }

        return [
            'qualifications' => $qualifications,
            'quotas' => $quotas,
        ];
    }

    protected function upsertSurvey(Project $supplier, array $item): Survey
    {
        $surveyId = trim((string) $item['survey_id']);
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

        return Survey::updateOrCreate(
            [
                'project_id' => $surveyId,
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
                'target_spec' => json_encode($item),
                'updated_at' => $this->parseTimestampOrNow($item['updated_at'] ?? null),
            ]
        );
    }

    public function persistSurveyQualifications(Project $supplier, Survey $survey, array $qualifications): int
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

    public function persistSurveyQuotas(Project $supplier, Survey $survey, array $quotas): int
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
}
