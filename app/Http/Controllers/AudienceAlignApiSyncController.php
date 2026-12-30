<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Question;
use App\Models\Survey;
use App\Models\SurveyQuotaQualification;
use App\Services\AudienceAlignFeedSyncService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AudienceAlignApiSyncController extends Controller
{
    public function __construct(
        protected AudienceAlignFeedSyncService $feedSync
    ) {
    }

    /**
     * Sync Audience-Align surveys from GET {base_url}/surveys (with qualifications & quotas).
     */
    public function syncSurveys(Request $request)
    {

        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return $this->errorResponse($request, 'Audience-Align Api (AAA) project not found.');
            }

            $page = max(1, (int) $request->input('page', 1));
            $perPage = max(1, min((int) $request->input('per_page', 15), 100));
            $filters = array_filter([
                'status' => $request->input('status'),
                'country_id' => $request->input('country_id'),
                'language_id' => $request->input('language_id'),
                'study_type_id' => $request->input('study_type_id'),
                'vertical_id' => $request->input('vertical_id'),
            ], fn ($v) => $v !== null && $v !== '');

            $result = $this->feedSync->syncSurveysPage(
                $supplier,
                $page,
                $perPage,
                $filters,
                ! $request->boolean('skip_sub_resources', false),
                false
            );

            $paginator = new LengthAwarePaginator(
                $result['items'],
                $result['total'],
                $result['per_page'],
                $result['current_page'],
                ['path' => $request->url(), 'query' => $request->except('page')]
            );

            // Only pause unseen surveys once all pages of an unfiltered sync finish.
            if (! $request->filled('status') && ! $request->filled('country_id') && ! $request->filled('language_id')) {
                $seenCacheKey = 'aa_feed_seen_survey_ids_' . $supplier->id;
                $seenIds = $result['current_page'] === 1 ? [] : Cache::get($seenCacheKey, []);
                $seenIds = array_values(array_unique(array_merge(
                    is_array($seenIds) ? $seenIds : [],
                    $result['survey_ids']
                )));

                if ($result['current_page'] >= $result['last_page']) {
                    Cache::forget($seenCacheKey);
                    $this->feedSync->pauseUnseenSurveys($supplier->id, $seenIds);
                } else {
                    Cache::put($seenCacheKey, $seenIds, now()->addMinutes(30));
                }
            }

            $updatedCount = Survey::where('api_project_id', $supplier->id)
                ->where('status', 'Live')
                ->count();

            $content = "Audience-Align surveys synced for page {$result['current_page']} of {$result['last_page']}.";

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $content,
                    'request_count' => $result['total'],
                    'synced_on_page' => $result['synced_on_page'],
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
                'syncedOnPage' => $result['synced_on_page'],
                'requestCount' => $result['total'],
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
        return $this->syncSingleSurveySubResource($request, $surveyId, 'qualifications');
    }

    /**
     * Sync quotas for one survey from GET {base_url}/surveys/{surveyId}/quotas.
     */
    public function syncSurveyQuotas(Request $request, string $surveyId)
    {
        return $this->syncSingleSurveySubResource($request, $surveyId, 'quotas');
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

            $this->feedSync->refreshTokenFromLogin($supplier, $email, $password);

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

    protected function syncSingleSurveySubResource(Request $request, string $surveyId, string $resourceType)
    {
        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return response()->json(['status' => false, 'message' => 'Audience-Align (AA) project not found.'], 404);
            }

            [$baseUrl, $token] = $this->feedSync->resolveFeedCredentials($supplier);
            $payload = $this->feedSync->fetchJson("{$baseUrl}/surveys/{$surveyId}/{$resourceType}", $token, [], $supplier);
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
            DB::transaction(function () use ($supplier, $survey, $items, $resourceType, &$syncedCount) {
                $syncedCount = $resourceType === 'qualifications'
                    ? $this->feedSync->persistSurveyQualifications($supplier, $survey, $items)
                    : $this->feedSync->persistSurveyQuotas($supplier, $survey, $items);
            });

            $response = [
                'status' => true,
                'message' => "Audience-Align survey {$resourceType} synced successfully.",
                'survey_id' => $surveyId,
                'synced_count' => $syncedCount,
                'total' => data_get($payload, 'meta.total', count($items)),
                'data' => $items,
            ];

            if ($resourceType === 'quotas') {
                $response['items'] = $survey->fresh(['surveyQuotaQualifications', 'supplier'])
                    ->resolveQuotaQualificationDisplayItems()
                    ->values();
            }

            return response()->json($response);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
        }
    }

    protected function syncSubResourcesPaginated(Request $request, string $resourceType)
    {
        @set_time_limit(180);

        try {
            $supplier = $this->resolveSupplier($request);
            if (! $supplier) {
                return $this->errorResponse($request, 'Audience-Align (AA) project not found.');
            }

            [$baseUrl, $token] = $this->feedSync->resolveFeedCredentials($supplier);
            $perPage = max(1, min((int) $request->input('per_page', 10), 50));

            $surveys = Survey::where('api_project_id', $supplier->id)
                ->where('status', 'Live')
                ->orderBy('id')
                ->paginate($perPage)
                ->withQueryString();

            $surveyIds = collect($surveys->items())
                ->pluck('project_id')
                ->map(fn ($id) => trim((string) $id))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $batchData = ! empty($surveyIds)
                ? $this->feedSync->fetchSurveySubResourcesBatch($baseUrl, $token, $surveyIds, [$resourceType], $supplier)
                : [$resourceType => []];

            $syncedOnPage = $this->feedSync->persistSubResourcesBatch(
                $supplier,
                $surveys->items(),
                $batchData,
                $resourceType
            );

            $updatedCount = $resourceType === 'qualifications'
                ? Question::where('project_id', $supplier->id)->count()
                : SurveyQuotaQualification::where('project_id', $supplier->id)->count();

            $content = "Audience-Align survey {$resourceType} synced for page {$surveys->currentPage()} of {$surveys->lastPage()}.";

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
        $supplierId = $request->filled('supplier_id') ? $request->integer('supplier_id') : null;

        return $this->feedSync->resolveSupplier($supplierId, false);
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
