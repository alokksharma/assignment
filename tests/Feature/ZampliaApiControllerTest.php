<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Language;
use App\Models\Project;
use App\Models\Question;
use App\Models\Survey;
use App\Models\User;
use App\Models\WorldLanguage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ZampliaApiControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_zamplia_serve_creates_and_updates_quota_qualifications_for_flat_and_nested_payloads(): void
    {
        if (! Schema::hasColumn('survey_question_options', 'survey_question_id')) {
            $this->markTestSkipped('survey_question_options.survey_question_id column has not been migrated.');
        }

        $supplier = Project::create([
            'name' => 'Zamplia Test',
            'client_name' => 'Zamplia Client',
            'billing_address' => 'Test Address',
            'code' => 'ZAM',
            'url' => 'https://api.zamplia.test',
            'supplier_id' => 'zam_acc',
            'supplier_token' => 'zam_token_123',
            'status' => 1,
        ]);

        $country = Country::create([
            'name' => 'Zamp Country',
            'short_name' => 'ZC',
            'iso_code' => 'ZCT',
            'code' => '991',
        ]);
        $language = Language::create([
            'name' => 'Zamp Language',
            'short_name' => 'zl',
        ]);
        WorldLanguage::create([
            'api_id' => $supplier->id,
            'api_lang_id' => 11,
            'name' => 'Zamp-ZL',
            'country_id' => $country->id,
            'language_id' => $language->id,
        ]);

        Question::create([
            'project_id' => $supplier->id,
            'question_id' => 43,
            'country_id' => $country->id,
            'language_id' => $language->id,
            'title' => 'GENDER',
            'question' => 'Gender?',
            'mapped_options' => [
                ['AnswerCode' => '1', 'AnswerText' => 'Male'],
                ['AnswerCode' => '2', 'AnswerText' => 'Female'],
            ],
            'control_type_id' => 1,
        ]);

        $staleSurvey = Survey::create([
            'project_id' => '999001',
            'api_project_id' => $supplier->id,
            'project_code' => '999001',
            'project_name' => 'Stale ZAM Survey',
            'status' => 'Live',
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'https://api.zamplia.test/Surveys/GetAllocatedSurveys' => Http::response([
                'result' => [
                    'data' => [
                        [
                            'SurveyId' => '10001',
                            'Name' => 'ZAM Flat Quota Survey',
                            'LanguageId' => 11,
                            'CollectPII' => 'Yes',
                            'IR' => 45,
                            'LOI' => 10,
                            'CPI' => 2.25,
                            'LastUpdateTimeStamp' => '2026-12-20T10:00:00Z',
                            'SurveyEndDate' => '2027-01-15',
                            'Device' => 'Desktop',
                        ],
                        [
                            'SurveyId' => '10002',
                            'Name' => 'ZAM Nested Quota Survey',
                            'LanguageId' => 11,
                        ],
                    ],
                ],
            ], 200),
            // Flat QuotaQualifications shape
            'https://api.zamplia.test/Surveys/GetSurveyQuotas?SurveyId=10001' => Http::response([
                'result' => [
                    'data' => [
                        'TotalQuotaCount' => 100,
                        'QuotaQualifications' => [
                            [
                                'QuestionId' => 42,
                                'AnswerCode' => '1',
                                'AnswerText' => 'Male',
                                'TotalQualificationCount' => 10,
                                'TotalQuotaCount' => 50,
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://api.zamplia.test/Surveys/GetSurveyQualifications?SurveyId=10001' => Http::response([
                'result' => [
                    'data' => [
                        [
                            'QuestionID' => 42,
                            'AnswerCodes' => ['1', '2'],
                        ],
                    ],
                ],
            ], 200),
            // Nested list of quota groups with QuotaQualifications + AnswerCodes array
            'https://api.zamplia.test/Surveys/GetSurveyQuotas?SurveyId=10002' => Http::response([
                'result' => [
                    'data' => [
                        [
                            'QuotaId' => 701,
                            'QuotaName' => 'Target Group A',
                            'TotalQuotaCount' => 40,
                            'CompletedCount' => 6,
                            'QuotaQualifications' => [
                                [
                                    'QuestionID' => 43,
                                    'AnswerCodes' => ['1', '2'],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://api.zamplia.test/Surveys/GetSurveyQualifications?SurveyId=10002' => Http::response([], 500),
        ]);

        // Page 1: flat QuotaQualifications
        $this->actingAs($user)
            ->getJson(route('api.servey', ['supplier_id' => $supplier->id, 'per_page' => 1, 'page' => 1, 'force' => 1]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('request_count', 2)
            ->assertJsonPath('synced_on_page', 1)
            ->assertJsonPath('has_more_pages', true);

        $this->assertSame('Pause', $staleSurvey->fresh()->status);
        $this->assertDatabaseHas('surveys', [
            'project_id' => '10001',
            'api_project_id' => $supplier->id,
            'quota' => 100,
        ]);
        $this->assertDatabaseHas('zampila_quotas', [
            'serve_id' => '10001',
        ]);
        $this->assertDatabaseHas('survey_quota_qualifications', [
            'question_id' => 42,
            'answer_code' => '1',
            'answer_text' => 'Male',
            'total_qualification_count' => 10,
            'total_quota_count' => 50,
        ]);

        // Page 2: nested quota list + AnswerCodes array + localized label lookup + 500 qualification tolerance
        $this->actingAs($user)
            ->getJson(route('api.servey', ['supplier_id' => $supplier->id, 'per_page' => 1, 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('synced_on_page', 1)
            ->assertJsonPath('has_more_pages', false);

        $survey2 = Survey::where('project_id', '10002')
            ->where('api_project_id', $supplier->id)
            ->firstOrFail();

        $this->assertSame(40, (int) $survey2->quota);
        $this->assertDatabaseHas('zampila_quotas', [
            'serve_id' => '10002',
        ]);
        $this->assertDatabaseHas('survey_quota_qualifications', [
            'survey_id' => $survey2->id,
            'project_id' => $supplier->id,
            'question_id' => 43,
            'answer_code' => '1',
            'answer_text' => 'Male',
            'total_qualification_count' => 6,
            'total_quota_count' => 40,
        ]);
        $this->assertDatabaseHas('survey_quota_qualifications', [
            'survey_id' => $survey2->id,
            'project_id' => $supplier->id,
            'question_id' => 43,
            'answer_code' => '2',
            'answer_text' => 'Female',
            'total_qualification_count' => 6,
            'total_quota_count' => 40,
        ]);
    }
}

