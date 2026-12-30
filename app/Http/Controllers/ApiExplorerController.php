<?php

namespace App\Http\Controllers;

use App\Models\ApiCountry;
use App\Models\ApiLanguage;
use App\Models\Project;
use App\Models\Survey;
use App\Models\WorldLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ApiExplorerController extends Controller
{
    public function index(Request $request)
    {
        $catalog = $this->getApiCatalog();
        $selectedKey = (string) $request->query('endpoint', 'aa_allocated_surveys');
        if (! isset($catalog[$selectedKey])) {
            $selectedKey = array_key_first($catalog);
        }

        return view('api_explorer.index', array_merge(
            $this->buildViewData($catalog, $selectedKey),
            ['fetchResult' => null]
        ));
    }

    public function fetch(Request $request)
    {
        $catalog = $this->getApiCatalog();
        $endpointKey = (string) $request->input('endpoint_key', '');

        if (! isset($catalog[$endpointKey])) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid API endpoint selected.',
                ], 422);
            }

            return redirect()->route('api.explorer')->with('error', 'Invalid API endpoint selected.');
        }

        $meta = $catalog[$endpointKey];

        try {
            $params = $this->validateAndCollectParams($request, $meta);
            $supplier = $this->resolveSupplierForEndpoint($request, $meta);

            if (! $supplier || empty($supplier->url)) {
                throw new \RuntimeException("Supplier configuration ({$meta['provider']}) with a valid API URL was not found.");
            }

            $startedAt = microtime(true);
            $result = match ($meta['provider']) {
                'AA' => $this->executeAudienceAlign($supplier, $meta, $params),
                'ZAM' => $this->executeZamplia($supplier, $meta, $params),
                default => $this->executeGenericGet($supplier, $meta, $params),
            };
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            $records = $this->extractRecords($result['payload'], $meta['record_keys'] ?? []);
            $columns = $this->extractColumns($records);

            $fetchResult = [
                'status' => true,
                'endpoint_key' => $endpointKey,
                'endpoint_label' => $meta['label'],
                'provider' => $meta['provider'],
                'method' => $meta['method'],
                'target_url' => $result['target_url'],
                'http_status' => $result['http_status'],
                'cached' => $result['cached'] ?? false,
                'duration_ms' => $durationMs,
                'total_records' => count($records),
                'columns' => $columns,
                'records' => $records,
                'payload' => $result['payload'],
                'params' => $params,
                'sync_url' => $this->buildSyncUrl($meta, $params, $supplier->id),
            ];

            if ($request->expectsJson()) {
                return response()->json($fetchResult);
            }

            return view('api_explorer.index', array_merge(
                $this->buildViewData($catalog, $endpointKey),
                ['fetchResult' => $fetchResult]
            ));
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => $e->validator->errors()->first() ?: 'Missing required parameters.',
                    'errors' => $e->errors(),
                ], 422);
            }

            return redirect()
                ->route('api.explorer', ['endpoint' => $endpointKey])
                ->withErrors($e->errors())
                ->withInput();
        } catch (\Throwable $th) {
            $status = 500;
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => $th->getMessage(),
                ], $status);
            }

            return view('api_explorer.index', array_merge(
                $this->buildViewData($catalog, $endpointKey),
                [
                    'fetchResult' => [
                        'status' => false,
                        'endpoint_key' => $endpointKey,
                        'endpoint_label' => $meta['label'],
                        'provider' => $meta['provider'],
                        'method' => $meta['method'],
                        'message' => $th->getMessage(),
                    ],
                ]
            ));
        }
    }

    protected function buildViewData(array $catalog, string $selectedKey): array
    {
        $suppliers = Project::select(['id', 'name', 'code'])->orderBy('id')->get();
        $aaProject = $suppliers->firstWhere('code', 'AA');
        $zamProject = $suppliers->firstWhere('code', 'ZAM');

        $aaCountries = collect();
        if ($aaProject && Schema::hasTable('api_countries')) {
            $aaCountries = ApiCountry::with('country:id,name,short_name')
                ->where('api_id', $aaProject->id)
                ->orderBy('api_country_id')
                ->get()
                ->map(fn ($row) => [
                    'value' => (string) $row->api_country_id,
                    'label' => trim(($row->country?->name ?? 'Country') . ' (' . $row->api_country_id . ')'),
                ])
                ->values();
        }

        $aaLanguages = collect();
        if ($aaProject && Schema::hasTable('api_languages')) {
            $aaLanguages = ApiLanguage::with('language:id,name,short_name')
                ->where('api_id', $aaProject->id)
                ->orderBy('api_language_id')
                ->get()
                ->map(fn ($row) => [
                    'value' => (string) $row->api_language_id,
                    'label' => trim(($row->language?->name ?? 'Language') . ' (' . $row->api_language_id . ')'),
                ])
                ->values();
        }

        $aaSurveys = $aaProject
            ? Survey::where('api_project_id', $aaProject->id)
                ->orderByDesc('id')
                ->limit(300)
                ->get(['project_id', 'project_name', 'project_code'])
                ->map(fn ($s) => [
                    'value' => (string) $s->project_id,
                    'label' => trim(($s->project_name ?: $s->project_code ?: $s->project_id) . ' [' . $s->project_id . ']'),
                ])
                ->values()
            : collect();

        $zamLanguages = Schema::hasTable('world_languages')
            ? WorldLanguage::orderBy('name')
                ->get(['api_lang_id', 'name'])
                ->map(fn ($row) => [
                    'value' => (string) $row->api_lang_id,
                    'label' => trim(($row->name ?: 'Language') . ' (' . $row->api_lang_id . ')'),
                ])
                ->values()
            : collect();

        $zamSurveys = $zamProject
            ? Survey::where('api_project_id', $zamProject->id)
                ->orderByDesc('id')
                ->limit(300)
                ->get(['project_id', 'project_name', 'project_code'])
                ->map(fn ($s) => [
                    'value' => (string) $s->project_id,
                    'label' => trim(($s->project_name ?: $s->project_code ?: $s->project_id) . ' [' . $s->project_id . ']'),
                ])
                ->values()
            : collect();

        return [
            'catalog' => $catalog,
            'selectedKey' => $selectedKey,
            'suppliers' => $suppliers,
            'aaCountries' => $aaCountries,
            'aaLanguages' => $aaLanguages,
            'aaSurveys' => $aaSurveys,
            'zamLanguages' => $zamLanguages,
            'zamSurveys' => $zamSurveys,
        ];
    }

    protected function validateAndCollectParams(Request $request, array $meta): array
    {
        $rawParams = $request->input('params', []);
        if (! is_array($rawParams)) {
            $rawParams = [];
        }

        $rules = [];
        $messages = [];
        $collected = [];

        foreach ($meta['params'] as $param) {
            $name = $param['name'];
            $value = $rawParams[$name] ?? $request->input($name);
            $isCheckbox = ($param['type'] ?? 'text') === 'checkbox';

            if ($isCheckbox) {
                $boolVal = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                if ($boolVal) {
                    $collected[$name] = 1;
                }
                continue;
            }

            $strVal = is_scalar($value) ? trim((string) $value) : '';
            if (! empty($param['required'])) {
                $rules[$name] = ['required', 'string'];
                $messages["{$name}.required"] = "{$param['label']} is required for {$meta['label']}.";
            }

            if ($strVal !== '') {
                $collected[$name] = $strVal;
            }
        }

        if (! empty($rules)) {
            validator($collected, $rules, $messages)->validate();
        }

        return $collected;
    }

    protected function resolveSupplierForEndpoint(Request $request, array $meta): ?Project
    {
        if ($request->filled('supplier_id')) {
            return Project::find($request->integer('supplier_id'));
        }

        if (in_array($meta['provider'], ['AA', 'ZAM'], true)) {
            return Project::where('code', $meta['provider'])->first();
        }

        return Project::whereNotNull('url')
            ->whereNotIn('code', ['AA', 'ZAM'])
            ->first();
    }

    protected function executeAudienceAlign(Project $supplier, array $meta, array $params): array
    {
        $baseUrl = rtrim((string) $supplier->url, '/');
        $path = $meta['path'];
        $method = strtoupper($meta['method']);
        $headers = [
            'X-Account-Id' => $supplier->supplier_id,
        ];

        $query = [];
        $body = [];

        foreach ($meta['params'] as $paramDef) {
            $name = $paramDef['name'];
            if (! array_key_exists($name, $params)) {
                continue;
            }
            $location = $paramDef['in'] ?? 'query';
            if ($location === 'header' && ! empty($paramDef['header'])) {
                $headers[$paramDef['header']] = $params[$name];
            } elseif ($location === 'body') {
                $body[$name] = $params[$name];
            } elseif ($location === 'query') {
                $query[$name] = $params[$name];
            }
        }

        $targetUrl = $baseUrl . $path . (! empty($query) ? '?' . http_build_query($query) : '');
        $force = ! empty($params['force']);
        $cacheTtl = (int) ($meta['cache_seconds'] ?? 0);
        $cacheKey = 'aa_explorer_' . $supplier->id . '_' . md5($method . '|' . $targetUrl . '|' . json_encode($headers));

        if ($method === 'GET' && $cacheTtl > 0 && ! $force && Cache::has($cacheKey)) {
            return [
                'http_status' => 200,
                'target_url' => $targetUrl,
                'payload' => Cache::get($cacheKey),
                'cached' => true,
            ];
        }

        $token = $this->generateAudienceAlignToken($supplier, $targetUrl);
        $headers['X-Authorization'] = $token;

        $pending = Http::withHeaders($headers);

        $response = match ($method) {
            'PUT' => $pending->asJson()->put($targetUrl, $body),
            'POST' => $pending->asJson()->post($targetUrl, $body),
            default => $pending->get($targetUrl),
        };

        $payload = $response->json();
        if (! is_array($payload)) {
            $payload = ['raw' => $response->body()];
        }

        if (! $response->successful()) {
            $detail = (string) ($payload['message'] ?? $payload['error'] ?? $response->body());
            throw new \RuntimeException("Audience-Align API failed (HTTP {$response->status()}): {$detail}");
        }

        if ($method === 'GET' && $cacheTtl > 0) {
            Cache::put($cacheKey, $payload, now()->addSeconds($cacheTtl));
        }

        return [
            'http_status' => $response->status(),
            'target_url' => $targetUrl,
            'payload' => $payload,
            'cached' => false,
        ];
    }

    protected function generateAudienceAlignToken(Project $supplier, string $targetUrl): string
    {
        $tokenUrl = rtrim((string) $supplier->url, '/') . '/authorization/token';

        $response = Http::withHeaders(['X-Account-Id' => $supplier->supplier_id])
            ->post($tokenUrl, [
                'url' => $targetUrl,
                'key' => $supplier->supplier_token,
            ]);

        if (! $response->successful()) {
            $detail = $response->json('message') ?? $response->json('error') ?? $response->body();
            throw new \RuntimeException("Failed to obtain Audience-Align token (HTTP {$response->status()}): {$detail}");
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

    protected function executeZamplia(Project $supplier, array $meta, array $params): array
    {
        $query = [];
        foreach ($meta['params'] as $paramDef) {
            $name = $paramDef['name'];
            if (($paramDef['in'] ?? 'query') === 'query' && array_key_exists($name, $params)) {
                $query[$name] = $params[$name];
            }
        }

        $baseUrl = rtrim((string) $supplier->url, '/');
        $targetUrl = $baseUrl . $meta['path'] . (! empty($query) ? '?' . http_build_query($query) : '');

        $response = Http::withHeaders([
                'ZAMP-KEY' => $supplier->supplier_token,
            ])
            ->get($baseUrl . $meta['path'], $query);

        $payload = $response->json();
        if (! is_array($payload)) {
            $payload = ['raw' => $response->body()];
        }

        if (! $response->successful()) {
            $detail = (string) ($payload['message'] ?? $payload['error'] ?? $response->body());
            throw new \RuntimeException("Zamplia API failed (HTTP {$response->status()}): {$detail}");
        }

        return [
            'http_status' => $response->status(),
            'target_url' => $targetUrl,
            'payload' => $payload,
            'cached' => false,
        ];
    }

    protected function executeGenericGet(Project $supplier, array $meta, array $params): array
    {
        $query = [];
        foreach ($meta['params'] as $paramDef) {
            $name = $paramDef['name'];
            if (($paramDef['in'] ?? 'query') === 'query' && array_key_exists($name, $params)) {
                $query[$name] = $params[$name];
            }
        }

        $baseUrl = rtrim((string) $supplier->url, '/');
        $targetUrl = $baseUrl . $meta['path'] . (! empty($query) ? '?' . http_build_query($query) : '');

        $headers = [];
        if (! empty($supplier->supplier_token)) {
            $headers['Authorization'] = 'Bearer ' . $supplier->supplier_token;
        }

        $response = Http::withHeaders($headers)->get($baseUrl . $meta['path'], $query);
        $payload = $response->json();
        if (! is_array($payload)) {
            $payload = ['raw' => $response->body()];
        }

        if (! $response->successful()) {
            $detail = (string) ($payload['message'] ?? $payload['error'] ?? $response->body());
            throw new \RuntimeException("Partner API failed (HTTP {$response->status()}): {$detail}");
        }

        return [
            'http_status' => $response->status(),
            'target_url' => $targetUrl,
            'payload' => $payload,
            'cached' => false,
        ];
    }

    protected function extractRecords(array $payload, array $recordKeys): array
    {
        if (array_is_list($payload)) {
            return $this->normalizeRowList($payload);
        }

        foreach (array_merge($recordKeys, ['data', 'result.data', 'result', 'items', 'records']) as $key) {
            $candidate = data_get($payload, $key);
            if (is_array($candidate)) {
                if (array_is_list($candidate)) {
                    return $this->normalizeRowList($candidate);
                }

                return [$candidate];
            }
        }

        return ! empty($payload) ? [$payload] : [];
    }

    protected function normalizeRowList(array $rows): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $normalized[] = $row;
            } elseif ($row !== null) {
                $normalized[] = ['value' => $row];
            }
        }

        return $normalized;
    }

    protected function extractColumns(array $records): array
    {
        $columns = [];
        foreach (array_slice($records, 0, 50) as $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach (array_keys($row) as $col) {
                $colName = (string) $col;
                if (! in_array($colName, $columns, true)) {
                    $columns[] = $colName;
                }
            }
        }

        return $columns;
    }

    protected function buildSyncUrl(array $meta, array $params, int $supplierId): ?string
    {
        $syncRoute = $meta['sync_route'] ?? null;
        if (! $syncRoute || ! \Illuminate\Support\Facades\Route::has($syncRoute)) {
            return null;
        }

        $routeParams = ['supplier_id' => $supplierId];
        if (! empty($meta['sync_route_param'])) {
            $paramName = $meta['sync_route_param'];
            if (empty($params[$paramName])) {
                return null;
            }
            $routeParamKey = $meta['sync_route_param_key'] ?? $paramName;
            $routeParams[$routeParamKey] = $params[$paramName];
        }

        foreach ($meta['params'] as $paramDef) {
            $name = $paramDef['name'];
            if (($meta['sync_route_param'] ?? null) === $name) {
                continue;
            }
            if (array_key_exists($name, $params)) {
                $routeParams[$name] = $params[$name];
            }
        }

        return route($syncRoute, $routeParams);
    }

    protected function getApiCatalog(): array
    {
        return [
            'aa_countries' => [
                'provider' => 'AA',
                'label' => 'AA Definitions - Countries',
                'method' => 'GET',
                'path' => '/definitions/country',
                'cache_seconds' => 600,
                'sync_route' => 'api.aa-country-sync',
                'sync_method' => 'GET',
                'record_keys' => ['countrys', 'countries'],
                'description' => 'Fetch supported Audience-Align countries.',
                'params' => [
                    ['name' => 'create_missing', 'label' => 'Create Missing Local Countries (Sync only)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                    ['name' => 'force', 'label' => 'Bypass 10-Min Cache (force)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                ],
            ],
            'aa_languages' => [
                'provider' => 'AA',
                'label' => 'AA Definitions - Languages',
                'method' => 'GET',
                'path' => '/definitions/language',
                'cache_seconds' => 600,
                'sync_route' => 'api.aa-lang-sync',
                'sync_method' => 'GET',
                'record_keys' => ['languages', 'language'],
                'description' => 'Fetch supported Audience-Align languages.',
                'params' => [
                    ['name' => 'create_missing', 'label' => 'Create Missing Local Languages (Sync only)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                    ['name' => 'force', 'label' => 'Bypass 10-Min Cache (force)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                ],
            ],
            'aa_study_types' => [
                'provider' => 'AA',
                'label' => 'AA Definitions - Study Types',
                'method' => 'GET',
                'path' => '/definitions/study_type',
                'cache_seconds' => 600,
                'sync_route' => null,
                'record_keys' => ['studyTypes', 'study_types'],
                'description' => 'Fetch study type IDs and names for filtering allocated surveys.',
                'params' => [
                    ['name' => 'force', 'label' => 'Bypass 10-Min Cache (force)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                ],
            ],
            'aa_verticals' => [
                'provider' => 'AA',
                'label' => 'AA Definitions - Verticals',
                'method' => 'GET',
                'path' => '/definitions/vertical',
                'cache_seconds' => 600,
                'sync_route' => null,
                'record_keys' => ['verticals'],
                'description' => 'Fetch vertical/category IDs and names for allocated surveys.',
                'params' => [
                    ['name' => 'force', 'label' => 'Bypass 10-Min Cache (force)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                ],
            ],
            'aa_qualifications' => [
                'provider' => 'AA',
                'label' => 'AA Definitions - Qualifications',
                'method' => 'GET',
                'path' => '/definitions/qualification',
                'cache_seconds' => 600,
                'sync_route' => 'api.aa-qualification-sync',
                'sync_method' => 'GET',
                'record_keys' => ['qualifications'],
                'description' => 'Fetch localized standard qualifications for a countryId & languageId pair.',
                'params' => [
                    ['name' => 'countryId', 'label' => 'API Country ID (countryId)', 'type' => 'aa_country', 'required' => true, 'in' => 'query', 'placeholder' => 'e.g. 229'],
                    ['name' => 'languageId', 'label' => 'API Language ID (languageId)', 'type' => 'aa_language', 'required' => true, 'in' => 'query', 'placeholder' => 'e.g. 5'],
                    ['name' => 'force', 'label' => 'Bypass 10-Min Cache (force)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                ],
            ],
            'aa_allocated_surveys' => [
                'provider' => 'AA',
                'label' => 'AA Surveys - Allocated Surveys',
                'method' => 'GET',
                'path' => '/survey/allocated_surveys',
                'cache_seconds' => 600,
                'sync_route' => 'api.aa-survey-sync',
                'sync_method' => 'GET',
                'record_keys' => ['surveys'],
                'description' => 'Fetch live allocated surveys with optional country, language, study type, and vertical filters.',
                'params' => [
                    ['name' => 'countryId', 'label' => 'API Country ID (countryId)', 'type' => 'aa_country', 'required' => false, 'in' => 'query', 'placeholder' => 'Optional'],
                    ['name' => 'languageId', 'label' => 'API Language ID (languageId)', 'type' => 'aa_language', 'required' => false, 'in' => 'query', 'placeholder' => 'Optional'],
                    ['name' => 'studyTypeId', 'label' => 'Study Type ID (studyTypeId)', 'type' => 'text', 'required' => false, 'in' => 'query', 'placeholder' => 'Optional'],
                    ['name' => 'verticalId', 'label' => 'Vertical ID (verticalId)', 'type' => 'text', 'required' => false, 'in' => 'query', 'placeholder' => 'Optional'],
                    ['name' => 'skip_sub_resources', 'label' => 'Skip Sub-Resources (Sync only)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                    ['name' => 'force', 'label' => 'Bypass 10-Min Cache (force)', 'type' => 'checkbox', 'required' => false, 'in' => 'meta'],
                ],
            ],
            'aa_survey_qualifications' => [
                'provider' => 'AA',
                'label' => 'AA Survey - Survey Qualifications',
                'method' => 'GET',
                'path' => '/survey/survey_qualifications',
                'cache_seconds' => 0,
                'sync_route' => 'api.aa-survey-qualifications',
                'sync_route_param' => 'surveyId',
                'sync_method' => 'GET',
                'record_keys' => ['qualifications'],
                'description' => 'Fetch qualification rules for a specific AA Survey ID (X-Survey-Id header).',
                'params' => [
                    ['name' => 'surveyId', 'label' => 'AA Survey ID (surveyId)', 'type' => 'aa_survey', 'required' => true, 'in' => 'header', 'header' => 'X-Survey-Id', 'placeholder' => 'e.g. QRBa0vakl99zTW1F'],
                ],
            ],
            'aa_survey_quotas' => [
                'provider' => 'AA',
                'label' => 'AA Survey - Survey Quotas',
                'method' => 'GET',
                'path' => '/survey/survey_quotas',
                'cache_seconds' => 0,
                'sync_route' => 'api.aa-survey-quotas',
                'sync_route_param' => 'surveyId',
                'sync_method' => 'GET',
                'record_keys' => ['quotas', 'surveyQuotas', 'survey_quotas'],
                'description' => 'Fetch quota cells for a specific AA Survey ID (X-Survey-Id header).',
                'params' => [
                    ['name' => 'surveyId', 'label' => 'AA Survey ID (surveyId)', 'type' => 'aa_survey', 'required' => true, 'in' => 'header', 'header' => 'X-Survey-Id', 'placeholder' => 'e.g. QRBa0vakl99zTW1F'],
                ],
            ],
            'aa_survey_progress' => [
                'provider' => 'AA',
                'label' => 'AA Survey - Survey Progress',
                'method' => 'GET',
                'path' => '/survey/survey_progress',
                'cache_seconds' => 0,
                'sync_route' => 'api.aa-survey-progress',
                'sync_route_param' => 'surveyId',
                'sync_method' => 'GET',
                'record_keys' => ['progress'],
                'description' => 'Fetch live progress stats for a specific AA Survey ID (X-Survey-Id header).',
                'params' => [
                    ['name' => 'surveyId', 'label' => 'AA Survey ID (surveyId)', 'type' => 'aa_survey', 'required' => true, 'in' => 'header', 'header' => 'X-Survey-Id', 'placeholder' => 'e.g. QRBa0vakl99zTW1F'],
                ],
            ],
            'aa_survey_redirects' => [
                'provider' => 'AA',
                'label' => 'AA Survey - Update Redirects',
                'method' => 'PUT',
                'path' => '/survey/survey_redirects',
                'cache_seconds' => 0,
                'sync_route' => null,
                'record_keys' => [],
                'description' => 'Update redirect URLs on Audience-Align for a specific Survey ID.',
                'params' => [
                    ['name' => 'surveyId', 'label' => 'AA Survey ID (surveyId)', 'type' => 'aa_survey', 'required' => true, 'in' => 'header', 'header' => 'X-Survey-Id', 'placeholder' => 'e.g. QRBa0vakl99zTW1F'],
                    ['name' => 'complete', 'label' => 'Complete URL', 'type' => 'text', 'required' => false, 'in' => 'body', 'placeholder' => 'https://.../c2s?ccode=[respondent_id]&status=1'],
                    ['name' => 'terminate', 'label' => 'Terminate URL', 'type' => 'text', 'required' => false, 'in' => 'body', 'placeholder' => 'https://.../c2s?ccode=[respondent_id]&status=2'],
                    ['name' => 'over_quota', 'label' => 'Over Quota URL', 'type' => 'text', 'required' => false, 'in' => 'body', 'placeholder' => 'https://.../c2s?ccode=[respondent_id]&status=3'],
                    ['name' => 'quality_termination', 'label' => 'Quality Termination URL', 'type' => 'text', 'required' => false, 'in' => 'body', 'placeholder' => 'https://.../c2s?ccode=[respondent_id]&status=4'],
                    ['name' => 'survey_close', 'label' => 'Survey Close URL', 'type' => 'text', 'required' => false, 'in' => 'body', 'placeholder' => 'https://.../c2s?ccode=[respondent_id]&status=2'],
                ],
            ],
            'zam_languages' => [
                'provider' => 'ZAM',
                'label' => 'Zamplia - Get Languages',
                'method' => 'GET',
                'path' => '/Attributes/GetLanguages',
                'cache_seconds' => 0,
                'sync_route' => 'api.lang-sync',
                'sync_method' => 'GET',
                'record_keys' => ['result.data'],
                'description' => 'Fetch Zamplia supported languages.',
                'params' => [],
            ],
            'zam_demographics' => [
                'provider' => 'ZAM',
                'label' => 'Zamplia - Get Demographics',
                'method' => 'GET',
                'path' => '/Attributes/GetDemoGraphics',
                'cache_seconds' => 0,
                'sync_route' => 'api.zamp-demographics',
                'sync_method' => 'GET',
                'record_keys' => ['result.data'],
                'description' => 'Fetch Zamplia demographics for a LanguageId.',
                'params' => [
                    ['name' => 'LanguageId', 'label' => 'Zamplia Language ID (LanguageId)', 'type' => 'zam_language', 'required' => true, 'in' => 'query', 'placeholder' => 'e.g. 1'],
                ],
            ],
            'zam_allocated_surveys' => [
                'provider' => 'ZAM',
                'label' => 'Zamplia - Get Allocated Surveys',
                'method' => 'GET',
                'path' => '/Surveys/GetAllocatedSurveys',
                'cache_seconds' => 0,
                'sync_route' => 'api.servey',
                'sync_method' => 'GET',
                'record_keys' => ['result.data'],
                'description' => 'Fetch all allocated surveys from Zamplia.',
                'params' => [],
            ],
            'zam_survey_qualifications' => [
                'provider' => 'ZAM',
                'label' => 'Zamplia - Get Survey Qualifications',
                'method' => 'GET',
                'path' => '/Surveys/GetSurveyQualifications',
                'cache_seconds' => 0,
                'sync_route' => null,
                'record_keys' => ['result.data'],
                'description' => 'Fetch qualification requirements for a Zamplia SurveyId.',
                'params' => [
                    ['name' => 'SurveyId', 'label' => 'Zamplia Survey ID (SurveyId)', 'type' => 'zam_survey', 'required' => true, 'in' => 'query', 'placeholder' => 'e.g. 12345'],
                ],
            ],
            'zam_survey_quotas' => [
                'provider' => 'ZAM',
                'label' => 'Zamplia - Get Survey Quotas',
                'method' => 'GET',
                'path' => '/Surveys/GetSurveyQuotas',
                'cache_seconds' => 0,
                'sync_route' => 'api.zamp-quota',
                'sync_route_param' => 'SurveyId',
                'sync_route_param_key' => 'surveyId',
                'sync_method' => 'GET',
                'record_keys' => ['result.data', 'result.data.QuotaQualifications'],
                'description' => 'Fetch quotas for a Zamplia SurveyId.',
                'params' => [
                    ['name' => 'SurveyId', 'label' => 'Zamplia Survey ID (SurveyId)', 'type' => 'zam_survey', 'required' => true, 'in' => 'query', 'placeholder' => 'e.g. 12345'],
                ],
            ],
            'mx_languages' => [
                'provider' => 'MX',
                'label' => 'Partner / Master - Languages',
                'method' => 'GET',
                'path' => '/languages',
                'cache_seconds' => 0,
                'sync_route' => 'languages.sync',
                'sync_method' => 'GET',
                'record_keys' => ['languages', 'data'],
                'description' => 'Fetch languages from configured non-AA/ZAM partner API.',
                'params' => [],
            ],
            'mx_countries' => [
                'provider' => 'MX',
                'label' => 'Partner / Master - Countries',
                'method' => 'GET',
                'path' => '/countries',
                'cache_seconds' => 0,
                'sync_route' => 'countries.sync',
                'sync_method' => 'GET',
                'record_keys' => ['countries', 'data'],
                'description' => 'Fetch countries from configured non-AA/ZAM partner API.',
                'params' => [],
            ],
            'mx_questions' => [
                'provider' => 'MX',
                'label' => 'Partner / Master - Questions',
                'method' => 'GET',
                'path' => '/questions',
                'cache_seconds' => 0,
                'sync_route' => 'questions.sync',
                'sync_method' => 'GET',
                'record_keys' => ['questions', 'data'],
                'description' => 'Fetch qualification questions from configured non-AA/ZAM partner API.',
                'params' => [],
            ],
            'mx_surveys' => [
                'provider' => 'MX',
                'label' => 'Partner / Master - Surveys',
                'method' => 'GET',
                'path' => '/surveys',
                'cache_seconds' => 0,
                'sync_route' => 'surveys.sync',
                'sync_method' => 'GET',
                'record_keys' => ['surveys', 'data'],
                'description' => 'Fetch surveys from configured non-AA/ZAM partner API.',
                'params' => [],
            ],
        ];
    }

    public function getSurveyAllocated(){

       $headers = [
            'X-Authorization' => '7c99507b769318c32ca355f9eca84751c1c9adfffe6f316592495faedd6a34cd',
            'X-Account-Id'    => '17dceb41b4c10863f2334833884d3066',
        ];

        $response = Http::withHeaders($headers)
            ->get('https://api.audience-align.com/supply-v1/survey/allocated_surveys');

        dd($response->json());
    }
}
