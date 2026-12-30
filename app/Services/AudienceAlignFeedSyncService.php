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

    protected ?bool $hasSurveyQuestionIdCol = null;

    public function resolveSupplier(?int $supplierId = null, bool $allowAaFallback = true): ?Project
    {
        if ($supplierId !== null) {
            return Project::findOrFail($supplierId);
        }

        $supplier = Project::where('code', 'AAA')->first();
        if ($supplier || ! $allowAaFallback) {
            return $supplier;
        }

        return Project::where('code', 'AA')->first();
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

            $configuredToken = ($email !== '' && $password !== '')
                ? $this->refreshTokenFromLogin($supplier, $email, $password)
                : trim((string) config('services.gmro_aa.token'));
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
        dd('ddddd');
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
        $response = Http::withToken($token)
            ->get($url, $query);

        if ($this->isUnauthenticatedResponse($response) && $retryOnUnauthorized && $supplier !== null) {
            $freshToken = $this->refreshTokenFromLogin($supplier);

            return $this->fetchJson($url, $freshToken, $query, $supplier, false);
        }

        if (! $response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('error') ?? $response->body());
            if ($response->status() === 429) {
                $retryAfter = $response->header('Retry-After');

                throw new \RuntimeException(
                    "Audience-Align Feed API rate limit exceeded. Please retry after "
                    . ($retryAfter ? "{$retryAfter} seconds." : "some time.")
                );
            }
            throw new \RuntimeException("Audience-Align Feed API failed (HTTP {$response->status()}): {$detail}");
        }

        $payload = $response->json() ?? [];
        if (isset($payload['status']) && $payload['status'] === false) {
            throw new \RuntimeException((string) ($payload['message'] ?? 'Audience-Align Feed API returned status=false.'));
        }

        return is_array($payload) ? $payload : [];
    }

    public function fetchSurveyEndpointData(
        string $baseUrl,
        string &$token,
        string $surveyId,
        string $resourceType,
        ?Project $supplier = null,
        bool $retryOnUnauthorized = true
    ): ?array {
        try {
            $response = Http::withToken($token)
                ->get("{$baseUrl}/surveys/{$surveyId}/{$resourceType}");

            if ($this->isUnauthenticatedResponse($response) && $retryOnUnauthorized && $supplier !== null) {
                $token = $this->refreshTokenFromLogin($supplier);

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

    /**
     * Fetch survey sub-resources concurrently via Http::pool, refreshing the token once if any return 401.
     */
    public function fetchSurveySubResourcesBatch(
        string $baseUrl,
        string &$token,
        array $surveyIds,
        array $resourceTypes = ['qualifications', 'quotas'],
        ?Project $supplier = null
    ): array {
        $results = array_fill_keys($resourceTypes, []);
        $tokenRefreshed = false;

        foreach (array_chunk($surveyIds, 10) as $chunkIds) {
            $pendingPairs = [];
            foreach ($chunkIds as $surveyId) {
                foreach ($resourceTypes as $type) {
                    $pendingPairs[] = ['surveyId' => (string) $surveyId, 'type' => $type];
                }
            }

            while (! empty($pendingPairs)) {
                $responses = Http::pool(function (Pool $pool) use ($baseUrl, $token, $pendingPairs) {
                    foreach ($pendingPairs as $pair) {
                        $pool->as("{$pair['type']}_{$pair['surveyId']}")
                            ->withToken($token)
                            ->get("{$baseUrl}/surveys/{$pair['surveyId']}/{$pair['type']}");
                    }
                });

                $retryUnauthorized = [];

                foreach ($pendingPairs as $pair) {
                    $resp = $responses["{$pair['type']}_{$pair['surveyId']}"] ?? null;
                    if (! $resp instanceof Response) {
                        continue;
                    }

                    if ($this->isUnauthenticatedResponse($resp) && ! $tokenRefreshed && $supplier !== null) {
                        $retryUnauthorized[] = $pair;
                        continue;
                    }

                    if ($resp->successful() && ($resp->json('status') ?? true) !== false && is_array($resp->json('data'))) {
                        $results[$pair['type']][$pair['surveyId']] = $resp->json('data');
                    }
                }

                if (! empty($retryUnauthorized) && ! $tokenRefreshed && $supplier !== null) {
                    $token = $this->refreshTokenFromLogin($supplier);
                    $tokenRefreshed = true;
                    $pendingPairs = $retryUnauthorized;
                    continue;
                }

                break;
            }
        }

        return $results;
    }

    public function syncSurveysPage(
        Project $supplier,
        int $page = 1,
        int $perPage = 15,
        array $filters = [],
        bool $fetchSubResources = true,
        bool $storeTargetSpec = false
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
            ? $this->fetchSurveySubResourcesBatch($baseUrl, $token, $surveyIds->all(), ['qualifications', 'quotas'], $supplier)
            : ['qualifications' => [], 'quotas' => []];

        $syncedOnPage = $this->persistSurveysBatch(
            $supplier,
            $items->all(),
            $subResources,
            $fetchSubResources,
            $storeTargetSpec
        );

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

    /**
     * Persist one page of surveys, qualifications, and quotas inside a single transaction with preloaded lookups.
     */
    public function persistSurveysBatch(
        Project $supplier,
        array $items,
        array $subResources,
        bool $fetchSubResources = true,
        bool $storeTargetSpec = false
    ): int {
        $surveyIds = array_values(array_unique(array_filter(array_map(
            fn ($item) => is_array($item) ? trim((string) ($item['survey_id'] ?? '')) : '',
            $items
        ))));

        if (empty($surveyIds)) {
            return 0;
        }

        $existingSurveys = Survey::where('api_project_id', $supplier->id)
            ->whereIn('project_id', $surveyIds)
            ->get()
            ->keyBy('project_id');

        $questionCache = $fetchSubResources
            ? $this->preloadQuestionCacheForSurveys($supplier, $items, $subResources)
            : [];

        $syncedOnPage = 0;

        DB::transaction(function () use (
            $supplier,
            $items,
            $existingSurveys,
            $fetchSubResources,
            $subResources,
            $storeTargetSpec,
            &$questionCache,
            &$syncedOnPage
        ) {
            $defaultStartDate = now()->format('Y-m-d');

            foreach ($items as $item) {
                $surveyId = trim((string) ($item['survey_id'] ?? ''));
                if ($surveyId === '') {
                    continue;
                }

                $survey = $this->persistSurveyRecord(
                    $supplier,
                    $item,
                    $existingSurveys->get($surveyId),
                    $defaultStartDate,
                    $storeTargetSpec
                );
                $existingSurveys->put($surveyId, $survey);

                if ($fetchSubResources) {
                    $quals = $subResources['qualifications'][$surveyId] ?? null;
                    if (is_array($quals)) {
                        $this->persistSurveyQualifications($supplier, $survey, $quals, $questionCache);
                    }

                    $quotas = $subResources['quotas'][$surveyId] ?? null;
                    if (is_array($quotas)) {
                        $this->persistSurveyQuotas($supplier, $survey, $quotas, $questionCache);
                    }
                }

                $syncedOnPage++;
            }
        });

        return $syncedOnPage;
    }

    /**
     * Persist batched qualifications or quotas across a page of already-persisted Survey models.
     */
    public function persistSubResourcesBatch(
        Project $supplier,
        array $surveys,
        array $batchData,
        string $resourceType
    ): int {
        $questionCache = $this->preloadQuestionCacheFromSubResources(
            $supplier,
            collect($surveys)->pluck('language_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all(),
            [$resourceType => $batchData[$resourceType] ?? []]
        );

        $syncedOnPage = 0;

        DB::transaction(function () use ($supplier, $surveys, $batchData, $resourceType, &$questionCache, &$syncedOnPage) {
            foreach ($surveys as $survey) {
                $items = $batchData[$resourceType][(string) $survey->project_id] ?? null;
                if (! is_array($items)) {
                    continue;
                }

                $syncedOnPage += $resourceType === 'qualifications'
                    ? $this->persistSurveyQualifications($supplier, $survey, $items, $questionCache)
                    : $this->persistSurveyQuotas($supplier, $survey, $items, $questionCache);
            }
        });

        return $syncedOnPage;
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

    public function persistSurveyQualifications(
        Project $supplier,
        Survey $survey,
        array $qualifications,
        ?array &$questionCache = null
    ): int {
        $parsedQuals = $this->parseQualificationsPayload($qualifications);
        if (empty($parsedQuals)) {
            return 0;
        }

        $now = now();
        $syncedQuestionIds = array_keys($parsedQuals);

        [$sqMap, $existingSqMap] = $this->ensureSurveyQuestions($survey, $syncedQuestionIds, $now);

        if ($this->hasSurveyQuestionIdColumn()) {
            $this->syncSurveyQuestionOptions($parsedQuals, $sqMap, $now);
        }

        if ($this->canPersistQuestionWithIds($survey->language_id, $survey->country_id)) {
            $this->upsertMasterQuestions($supplier, $survey, $parsedQuals, $now, $questionCache);
        }

        $this->deleteStaleSurveyQuestions($survey, $existingSqMap, $syncedQuestionIds);

        return count($parsedQuals);
    }

    public function persistSurveyQuotas(
        Project $supplier,
        Survey $survey,
        array $quotas,
        ?array &$questionCache = null
    ): int {
        $parsedQuotaRows = $this->parseQuotasPayload($quotas);
        if (empty($parsedQuotaRows)) {
            return 0;
        }

        $referencedQids = array_values(array_unique(array_map(
            fn ($row) => (string) $row['question_id'],
            $parsedQuotaRows
        )));

        $localizedLabels = $this->resolveLocalizedOptionLabels($supplier, $survey, $referencedQids, $questionCache);
        $now = now();

        $optionQuotaByKey = $this->syncSurveyQuotaQualifications(
            $supplier,
            $survey,
            $parsedQuotaRows,
            $localizedLabels,
            $now
        );

        if ($this->hasSurveyQuestionIdColumn() && ! empty($optionQuotaByKey)) {
            $this->syncOptionQuotas($survey, $referencedQids, $optionQuotaByKey, $now);
        }

        return count($parsedQuotaRows);
    }

    protected function isUnauthenticatedResponse(Response $response): bool
    {
        if ($response->status() === 401) {
            return true;
        }

        return strcasecmp(trim((string) $response->json('message')), 'Unauthenticated.') === 0;
    }

    protected function persistSurveyRecord(
        Project $supplier,
        array $item,
        ?Survey $existingSurvey,
        string $defaultStartDate,
        bool $storeTargetSpec
    ): Survey {
        $surveyId = trim((string) $item['survey_id']);
        $category = trim((string) (
            data_get($item, 'vertical.name')
            ?? data_get($item, 'vertical.title')
            ?? ($item['vertical_name'] ?? 'Consumer')
        ));

        $attributes = [
            'project_code' => $item['survey_code'] ?? $surveyId,
            'project_name' => $item['survey_name'] ?? ($item['survey_code'] ?? $surveyId),
            'country_id' => $item['country']['country_id'] ?? null,
            'language_id' => $item['language']['language_id'] ?? null,
            'category' => $category !== '' ? $category : 'Consumer',
            'currency' => $item['currency'] ?? 'USD',
            'audience_type' => $item['audience_type'] ?? 'B2C',
            'pii_collection' => filter_var($item['collect_pii'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No',
            'application_download' => 'No',
            'facial_coding' => 'No',
            'project_ir' => $item['ir'] ?? null,
            'project_loi' => $item['loi'] ?? null,
            'cpi' => $item['cpi'] ?? null,
            'quota' => (int) ($item['completes_needed'] ?? 0),
            'project_start_date' => $this->parseDateOrDefault($item['last_synced_at'] ?? null, $defaultStartDate),
            'project_end_date' => $this->parseEndDate($item['survey_end_date'] ?? null, $item['survey_end_date_ms'] ?? null),
            'live_url' => $item['live_link'] ?? null,
            'test_url' => $item['test_link'] ?? ($item['live_link'] ?? null),
            'status' => $this->normalizeStatus($item['status'] ?? 'Live'),
            'device_type' => $this->resolveDeviceType($item),
            'target_spec' => $storeTargetSpec ? json_encode($item) : null,
            'updated_at' => $this->parseTimestampOrNow($item['updated_at'] ?? null),
        ];

        if ($existingSurvey) {
            $existingSurvey->fill($attributes)->save();

            return $existingSurvey;
        }

        return Survey::create(array_merge([
            'project_id' => $surveyId,
            'api_project_id' => $supplier->id,
        ], $attributes));
    }

    /**
     * Preload Question models referenced across the current page once to eliminate per-survey queries.
     */
    protected function preloadQuestionCacheForSurveys(Project $supplier, array $items, array $subResources): array
    {
        $languageIds = [];
        foreach ($items as $item) {
            $langId = $item['language']['language_id'] ?? null;
            if ($langId !== null && $langId !== '') {
                $languageIds[(int) $langId] = (int) $langId;
            }
        }

        return $this->preloadQuestionCacheFromSubResources($supplier, array_values($languageIds), $subResources);
    }

    protected function preloadQuestionCacheFromSubResources(Project $supplier, array $languageIds, array $subResources): array
    {
        $questionIds = [];

        foreach ($subResources as $bySurvey) {
            if (! is_array($bySurvey)) {
                continue;
            }
            foreach ($bySurvey as $rows) {
                if (! is_array($rows)) {
                    continue;
                }
                foreach ($rows as $row) {
                    $qid = is_array($row) ? trim((string) ($row['qualification_id'] ?? $row['question_id'] ?? '')) : '';
                    if ($qid !== '') {
                        $questionIds[$qid] = $qid;
                    }
                }
            }
        }

        if (empty($questionIds)) {
            return [];
        }

        $cache = [];
        $rows = Question::where('project_id', $supplier->id)
            ->when(! empty($languageIds), fn ($q) => $q->whereIn('language_id', $languageIds))
            ->whereIn('question_id', array_values($questionIds))
            ->get();

        foreach ($rows as $row) {
            $cache[$this->questionCacheKey($row->language_id, (string) $row->question_id)] = $row;
        }

        return $cache;
    }

    protected function questionCacheKey(?int $languageId, string $questionId): string
    {
        return (int) ($languageId ?? 0) . '|' . $questionId;
    }

    protected function parseQualificationsPayload(array $qualifications): array
    {
        $parsed = [];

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

            [$mappedOptions, $selectedOptions, $fromRange, $toRange] = $this->parseQualificationOptions($qualification);

            $parsed[$questionId] = [
                'question_id' => $questionId,
                'name' => $qualification['name'] ?? null,
                'question_text' => $qualification['question_text'] ?? null,
                'control_type_id' => $this->resolveControlTypeId((string) ($qualification['question_type'] ?? '')),
                'mapped_options' => $mappedOptions,
                'selected_options' => $selectedOptions,
                'from_range' => $fromRange,
                'to_range' => $toRange,
            ];
        }

        return $parsed;
    }

    protected function parseQualificationOptions(array $qualification): array
    {
        $mappedOptions = [];
        $selectedOptions = [];
        $fromRange = null;
        $toRange = null;

        foreach ($qualification['range_sets'] ?? [] as $range) {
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
                $mappedOptions[$rangeText] = ['option_text' => $rangeText, 'conditionCode' => $rangeText];
                $selectedOptions[$rangeText] = ['code' => $rangeText, 'text' => $rangeText];
            }
        }

        $conditions = $qualification['conditions'] ?? [];
        if (is_array($conditions) && ! empty($conditions)) {
            $hasValidTrue = false;
            foreach ($conditions as $c) {
                if (is_array($c) && array_key_exists('validCondition', $c) && $c['validCondition'] === true) {
                    $hasValidTrue = true;
                    break;
                }
            }

            foreach ($conditions as $index => $condition) {
                if (! is_array($condition)) {
                    $code = trim((string) $condition);
                    if ($code !== '') {
                        $mappedOptions[$code] = ['option_text' => $code, 'conditionCode' => $code];
                        $selectedOptions[$code] = ['code' => $code, 'text' => $code];
                    }
                    continue;
                }

                $code = trim((string) ($condition['conditionCode'] ?? $condition['optionId'] ?? $condition['id'] ?? $index));
                if ($code === '') {
                    continue;
                }

                $text = trim((string) ($condition['conditionName'] ?? $condition['text'] ?? $condition['optionText'] ?? $code));
                $resolvedText = $text !== '' ? $text : $code;

                $mappedOptions[$code] = ['option_text' => $resolvedText, 'conditionCode' => $code];

                $isValid = ! $hasValidTrue
                    || ! array_key_exists('validCondition', $condition)
                    || filter_var($condition['validCondition'], FILTER_VALIDATE_BOOLEAN);

                if ($isValid) {
                    $selectedOptions[$code] = ['code' => $code, 'text' => $resolvedText];
                }
            }
        }

        foreach ($qualification['zip_codes'] ?? [] as $zip) {
            $zipCode = trim((string) $zip);
            if ($zipCode !== '') {
                $mappedOptions[$zipCode] = ['option_text' => $zipCode, 'conditionCode' => $zipCode];
                $selectedOptions[$zipCode] = ['code' => $zipCode, 'text' => $zipCode];
            }
        }

        return [$mappedOptions, $selectedOptions, $fromRange, $toRange];
    }

    protected function ensureSurveyQuestions(Survey $survey, array $questionIds, Carbon $now): array
    {
        $existingSqMap = $survey->surveyQuestions()
            ->pluck('id', 'question_id')
            ->all();

        $missingRows = [];
        foreach ($questionIds as $qid) {
            if (! isset($existingSqMap[$qid])) {
                $missingRows[] = [
                    'survey_id' => $survey->id,
                    'question_id' => $qid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (! empty($missingRows)) {
            SurveyQuestion::insert($missingRows);
            $sqMap = $survey->surveyQuestions()
                ->pluck('id', 'question_id')
                ->all();

            return [$sqMap, $existingSqMap];
        }

        return [$existingSqMap, $existingSqMap];
    }

    protected function syncSurveyQuestionOptions(array $parsedQuals, array $sqMap, Carbon $now): void
    {
        $activeSqIds = [];
        foreach (array_keys($parsedQuals) as $qid) {
            if (isset($sqMap[$qid])) {
                $activeSqIds[] = (int) $sqMap[$qid];
            }
        }

        if (empty($activeSqIds)) {
            return;
        }

        $existingByKey = SurveyQuestionOption::whereIn('survey_question_id', $activeSqIds)
            ->get(['id', 'survey_question_id', 'question_id', 'option', 'option_quota', 'option_text', 'created_at'])
            ->keyBy(fn ($row) => "{$row->survey_question_id}|{$row->question_id}|{$row->option}")
            ->all();

        $desiredKeys = [];
        $insertRows = [];
        $updateRows = [];

        foreach ($parsedQuals as $qid => $pq) {
            $sqId = (int) ($sqMap[$qid] ?? 0);
            if ($sqId <= 0) {
                continue;
            }

            foreach ($pq['selected_options'] as $opt) {
                $optCode = Str::limit($opt['code'], 255, '');
                $optText = Str::limit($opt['text'], 255, '');
                $key = "{$sqId}|{$qid}|{$optCode}";
                $desiredKeys[$key] = true;

                $existing = $existingByKey[$key] ?? null;
                if (! $existing) {
                    $insertRows[] = [
                        'survey_question_id' => $sqId,
                        'question_id' => $qid,
                        'option' => $optCode,
                        'option_text' => $optText,
                        'option_quota' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } elseif ((string) $existing->option_text !== $optText) {
                    $updateRows[] = [
                        'id' => $existing->id,
                        'survey_question_id' => $existing->survey_question_id,
                        'question_id' => $existing->question_id,
                        'option' => $existing->option,
                        'option_quota' => (int) ($existing->option_quota ?? 0),
                        'option_text' => $optText,
                        'created_at' => $existing->created_at ?? $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        $deleteIds = [];
        foreach ($existingByKey as $key => $existing) {
            if (! isset($desiredKeys[$key])) {
                $deleteIds[] = $existing->id;
            }
        }

        if (! empty($deleteIds)) {
            SurveyQuestionOption::whereIn('id', $deleteIds)->delete();
        }
        foreach (array_chunk($insertRows, 500) as $chunk) {
            SurveyQuestionOption::insert($chunk);
        }
        foreach (array_chunk($updateRows, 500) as $chunk) {
            SurveyQuestionOption::upsert($chunk, ['id'], ['option_text', 'updated_at']);
        }
    }

    protected function upsertMasterQuestions(
        Project $supplier,
        Survey $survey,
        array $parsedQuals,
        Carbon $now,
        ?array &$questionCache = null
    ): void {
        $questionIds = array_keys($parsedQuals);

        if (is_array($questionCache)) {
            $existingQuestions = collect();
            foreach ($questionIds as $qid) {
                $cached = $questionCache[$this->questionCacheKey($survey->language_id, (string) $qid)] ?? null;
                if ($cached) {
                    $existingQuestions->put((string) $qid, $cached);
                }
            }
        } else {
            $existingQuestions = Question::where('project_id', $supplier->id)
                ->where('language_id', $survey->language_id)
                ->whereIn('question_id', $questionIds)
                ->get()
                ->keyBy(fn ($q) => (string) $q->question_id);
        }

        $insertRows = [];
        $updateRows = [];
        $insertedQids = [];

        foreach ($parsedQuals as $qid => $pq) {
            $existingQ = $existingQuestions->get((string) $qid);
            $finalMappedOptions = ! empty($pq['mapped_options'])
                ? $pq['mapped_options']
                : ($existingQ?->mapped_options ?? []);
            $encodedMappedOptions = json_encode($finalMappedOptions);

            $title = $pq['name'] ?? $existingQ?->title;
            $questionText = $pq['question_text'] ?? $pq['name'] ?? $existingQ?->question;
            $fromRange = $pq['from_range'] ?? $existingQ?->from_range;
            $toRange = $pq['to_range'] ?? $existingQ?->to_range;

            if (! $existingQ) {
                $insertedQids[] = (string) $qid;
                $insertRows[] = [
                    'project_id' => $supplier->id,
                    'question_id' => $qid,
                    'country_id' => $survey->country_id,
                    'language_id' => $survey->language_id,
                    'control_type_id' => $pq['control_type_id'],
                    'title' => $title,
                    'question' => $questionText,
                    'mapped_options' => $encodedMappedOptions,
                    'from_range' => $fromRange,
                    'to_range' => $toRange,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                continue;
            }

            $isDirty = (int) $existingQ->country_id !== (int) $survey->country_id
                || (string) $existingQ->title !== (string) $title
                || (string) $existingQ->question !== (string) $questionText
                || json_encode($existingQ->mapped_options ?? []) !== $encodedMappedOptions
                || (int) $existingQ->control_type_id !== (int) $pq['control_type_id']
                || (string) ($existingQ->from_range ?? '') !== (string) ($fromRange ?? '')
                || (string) ($existingQ->to_range ?? '') !== (string) ($toRange ?? '');

            if ($isDirty) {
                $updateRows[] = [
                    'id' => $existingQ->id,
                    'project_id' => $supplier->id,
                    'question_id' => $qid,
                    'country_id' => $survey->country_id,
                    'language_id' => $survey->language_id,
                    'control_type_id' => $pq['control_type_id'],
                    'title' => $title,
                    'question' => $questionText,
                    'mapped_options' => $encodedMappedOptions,
                    'from_range' => $fromRange,
                    'to_range' => $toRange,
                    'created_at' => $existingQ->created_at ?? $now,
                    'updated_at' => $now,
                ];

                if (is_array($questionCache)) {
                    $existingQ->mapped_options = $finalMappedOptions;
                    $existingQ->title = $title;
                    $existingQ->question = $questionText;
                    $existingQ->country_id = $survey->country_id;
                    $existingQ->control_type_id = $pq['control_type_id'];
                    $existingQ->from_range = $fromRange;
                    $existingQ->to_range = $toRange;
                }
            }
        }

        foreach (array_chunk($insertRows, 250) as $chunk) {
            Question::insert($chunk);
        }

        foreach (array_chunk($updateRows, 250) as $chunk) {
            Question::upsert(
                $chunk,
                ['id'],
                ['country_id', 'title', 'question', 'mapped_options', 'control_type_id', 'from_range', 'to_range', 'updated_at']
            );
        }

        if (is_array($questionCache) && ! empty($insertedQids)) {
            $freshInserted = Question::where('project_id', $supplier->id)
                ->where('language_id', $survey->language_id)
                ->whereIn('question_id', $insertedQids)
                ->get();
            foreach ($freshInserted as $row) {
                $questionCache[$this->questionCacheKey($survey->language_id, (string) $row->question_id)] = $row;
            }
        }
    }

    protected function deleteStaleSurveyQuestions(Survey $survey, array $existingSqMap, array $syncedQuestionIds): void
    {
        $activeLookup = array_flip($syncedQuestionIds);
        $staleIds = [];

        foreach ($existingSqMap as $qid => $sqId) {
            if (! isset($activeLookup[(string) $qid])) {
                $staleIds[] = $sqId;
            }
        }

        if (empty($staleIds)) {
            return;
        }

        if ($this->hasSurveyQuestionIdColumn()) {
            SurveyQuestionOption::whereIn('survey_question_id', $staleIds)->delete();
        }
        SurveyQuestion::whereIn('id', $staleIds)->delete();
    }

    protected function parseQuotasPayload(array $quotas): array
    {
        $parsed = [];

        foreach ($quotas as $quotaGroup) {
            if (! is_array($quotaGroup)) {
                continue;
            }

            $rawQuestionId = $quotaGroup['qualification_id'] ?? $quotaGroup['question_id'] ?? null;
            if ($rawQuestionId === null || $rawQuestionId === '' || ! ctype_digit((string) $rawQuestionId)) {
                continue;
            }

            $questionId = (int) $rawQuestionId;
            foreach ($quotaGroup['criteria'] ?? [] as $criterion) {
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
                $answerCode = Str::limit($conditionCode, 255, '');

                $parsed["{$questionId}:{$answerCode}"] = [
                    'question_id' => $questionId,
                    'answer_code' => $answerCode,
                    'explicit_text' => $explicitText,
                    'condition_code' => $conditionCode,
                    'completed_count' => $completedCount,
                    'required_count' => $requiredCount,
                ];
            }
        }

        return $parsed;
    }

    protected function resolveLocalizedOptionLabels(
        Project $supplier,
        Survey $survey,
        array $referencedQids,
        ?array $questionCache = null
    ): array {
        if (is_array($questionCache) && ! empty($survey->language_id)) {
            $questionRows = collect();
            foreach ($referencedQids as $qid) {
                $cached = $questionCache[$this->questionCacheKey($survey->language_id, (string) $qid)] ?? null;
                if ($cached) {
                    $questionRows->push($cached);
                }
            }
        } else {
            $questionRows = Question::where('project_id', $supplier->id)
                ->when(! empty($survey->language_id), fn ($q) => $q->where('language_id', $survey->language_id))
                ->whereIn('question_id', $referencedQids)
                ->get(['question_id', 'mapped_options']);
        }

        $localizedLabels = [];
        foreach ($questionRows as $qRow) {
            $labels = Question::extractMappedOptionLabels($qRow->mapped_options ?? []);
            if (! empty($labels)) {
                $localizedLabels[(string) $qRow->question_id] = $labels;
            }
        }

        return $localizedLabels;
    }

    protected function syncSurveyQuotaQualifications(
        Project $supplier,
        Survey $survey,
        array $parsedQuotaRows,
        array $localizedLabels,
        Carbon $now
    ): array {
        $existingQuotasByKey = SurveyQuotaQualification::where('survey_id', $survey->id)
            ->where('project_id', $supplier->id)
            ->get(['id', 'question_id', 'answer_code', 'answer_text', 'total_qualification_count', 'total_quota_count', 'created_at'])
            ->keyBy(fn ($row) => "{$row->question_id}:{$row->answer_code}");

        $insertRows = [];
        $updateRows = [];
        $optionQuotaByKey = [];

        foreach ($parsedQuotaRows as $compositeKey => $pq) {
            $answerText = $pq['explicit_text'] !== ''
                ? $pq['explicit_text']
                : ($localizedLabels[(string) $pq['question_id']][$pq['condition_code']] ?? $pq['condition_code']);
            $answerText = Str::limit($answerText, 255, '');

            $optionQuotaByKey[$pq['question_id'] . '|' . $pq['answer_code']] = $pq['required_count'];

            $existing = $existingQuotasByKey->get($compositeKey);
            if (! $existing) {
                $insertRows[] = [
                    'survey_id' => $survey->id,
                    'project_id' => $supplier->id,
                    'question_id' => $pq['question_id'],
                    'answer_code' => $pq['answer_code'],
                    'answer_text' => $answerText,
                    'total_qualification_count' => $pq['completed_count'],
                    'total_quota_count' => $pq['required_count'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } elseif (
                (string) $existing->answer_text !== $answerText
                || (int) $existing->total_qualification_count !== $pq['completed_count']
                || (int) $existing->total_quota_count !== $pq['required_count']
            ) {
                $updateRows[] = [
                    'id' => $existing->id,
                    'survey_id' => $survey->id,
                    'project_id' => $supplier->id,
                    'question_id' => $pq['question_id'],
                    'answer_code' => $pq['answer_code'],
                    'answer_text' => $answerText,
                    'total_qualification_count' => $pq['completed_count'],
                    'total_quota_count' => $pq['required_count'],
                    'created_at' => $existing->created_at ?? $now,
                    'updated_at' => $now,
                ];
            }
        }

        $deleteIds = [];
        foreach ($existingQuotasByKey as $compositeKey => $existing) {
            if (! isset($parsedQuotaRows[$compositeKey])) {
                $deleteIds[] = $existing->id;
            }
        }

        if (! empty($deleteIds)) {
            SurveyQuotaQualification::whereIn('id', $deleteIds)->delete();
        }
        foreach (array_chunk($insertRows, 500) as $chunk) {
            SurveyQuotaQualification::insert($chunk);
        }
        foreach (array_chunk($updateRows, 500) as $chunk) {
            SurveyQuotaQualification::upsert(
                $chunk,
                ['id'],
                ['answer_text', 'total_qualification_count', 'total_quota_count', 'updated_at']
            );
        }

        return $optionQuotaByKey;
    }

    protected function syncOptionQuotas(Survey $survey, array $referencedQids, array $optionQuotaByKey, Carbon $now): void
    {
        $sqIds = $survey->surveyQuestions()
            ->whereIn('question_id', $referencedQids)
            ->pluck('id')
            ->all();

        if (empty($sqIds)) {
            return;
        }

        $existingOptions = SurveyQuestionOption::whereIn('survey_question_id', $sqIds)
            ->whereIn('question_id', $referencedQids)
            ->get(['id', 'survey_question_id', 'question_id', 'option', 'option_quota', 'option_text', 'created_at']);

        $updateRows = [];
        foreach ($existingOptions as $optRow) {
            $lookupKey = (int) $optRow->question_id . '|' . $optRow->option;
            if (! isset($optionQuotaByKey[$lookupKey])) {
                continue;
            }

            $targetQuota = $optionQuotaByKey[$lookupKey];
            if ((int) ($optRow->option_quota ?? 0) !== $targetQuota) {
                $updateRows[] = [
                    'id' => $optRow->id,
                    'survey_question_id' => $optRow->survey_question_id,
                    'question_id' => $optRow->question_id,
                    'option' => $optRow->option,
                    'option_quota' => $targetQuota,
                    'option_text' => (string) ($optRow->option_text ?? ''),
                    'created_at' => $optRow->created_at ?? $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($updateRows, 500) as $chunk) {
            SurveyQuestionOption::upsert($chunk, ['id'], ['option_quota', 'updated_at']);
        }
    }

    protected function hasSurveyQuestionIdColumn(): bool
    {
        return $this->hasSurveyQuestionIdCol ??= Schema::hasColumn('survey_question_options', 'survey_question_id');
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
