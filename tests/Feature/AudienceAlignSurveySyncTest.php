<?php

namespace Tests\Feature;

use App\Models\ApiCountry;
use App\Models\ApiLanguage;
use App\Models\Country;
use App\Models\Language;
use App\Models\Project;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AudienceAlignSurveySyncTest extends TestCase
{
    use DatabaseTransactions;

    public function test_audience_align_survey_controller_syncs_surveys_qualifications_and_quotas(): void
    {
        if (! Schema::hasTable('api_countries') || ! Schema::hasTable('api_languages')) {
            $this->markTestSkipped('api_countries / api_languages tables have not been migrated.');
        }

        $project = Project::create([
            'name' => 'Audience Align',
            'client_name' => 'Audience Align',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'https://api.audience-align.com/supply-v1',
            'supplier_id' => 'aa_account_id',
            'supplier_token' => 'aa_secret_key',
            'status' => 1,
        ]);

        $country = Country::create([
            'name' => 'Survey Country',
            'short_name' => 'SC',
            'iso_code' => 'SCT',
            'code' => '994',
        ]);
        $language = Language::create([
            'name' => 'Survey Language',
            'short_name' => 'sl',
        ]);

        ApiCountry::create([
            'api_id' => $project->id,
            'api_country_id' => '301',
            'country_id' => $country->id,
        ]);
        ApiLanguage::create([
            'api_id' => $project->id,
            'api_language_id' => '401',
            'language_id' => $language->id,
        ]);

        $staleSurvey = Survey::create([
            'project_id' => 'AA-OLD-1',
            'api_project_id' => $project->id,
            'project_code' => 'AA-OLD-1',
            'project_name' => 'Old Survey',
            'status' => 'Live',
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'https://api.audience-align.com/supply-v1/authorization/token' => Http::response([
                'status' => true,
                'hash' => 'aa_survey_hash',
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/allocated_surveys*' => Http::response([
                'resultCount' => 1,
                'surveys' => [
                    [
                        'surveyId' => 'QSnoUStJDXiANB',
                        'surveyCode' => 'AA-100',
                        'surveyName' => 'AA Live Survey',
                        'countryId' => 301,
                        'languageId' => 401,
                        'collectPII' => false,
                        'IR' => 60,
                        'LOI' => 8,
                        'CPI' => 2.5,
                        'completesNeeded' => 120,
                        'isMobileAllowed' => true,
                        'isTabletAllowed' => false,
                        'isDesktopAllowed' => true,
                        'audienceType' => 'B2C',
                        'liveLink' => 'https://survey.audience-align.com/start?rid=[respondent_id]',
                        'testLink' => 'https://survey.audience-align.com/test?rid=[respondent_id]',
                    ],
                ],
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_qualifications' => Http::response([
                'qualifications' => [
                    [
                        'qualificationId' => 701,
                        'name' => 'GENDER',
                        'question' => 'What is your gender?',
                        'type' => 'SingleSelect',
                        'criteria' => [
                            ['conditionCode' => '1', 'text' => 'Male'],
                        ],
                    ],
                ],
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_quotas' => Http::response([
                'quotas' => [
                    [
                        'qualificationId' => 701,
                        'conditionCode' => '1',
                        'requiredCount' => 60,
                    ],
                ],
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_progress' => Http::response([
                'status' => true,
                'progress' => ['completes' => 15],
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_redirects' => Http::response([
                'status' => true,
                'message' => 'Redirects updated',
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-survey-sync'))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('request_count', 1)
            ->assertJsonPath('updated_count', 1);

        $survey = Survey::where('project_id', 'QSnoUStJDXiANB')
            ->where('api_project_id', $project->id)
            ->first();

        $this->assertNotNull($survey);
        $this->assertSame($country->id, $survey->country_id);
        $this->assertSame($language->id, $survey->language_id);
        $this->assertSame('AA Live Survey', $survey->project_name);
        $this->assertSame('Mobile,Desktop', $survey->device_type);
        $this->assertSame('Pause', $staleSurvey->fresh()->status);

        $this->assertDatabaseHas('survey_questions', [
            'survey_id' => $survey->id,
            'question_id' => '701',
        ]);
        $this->assertDatabaseHas('survey_quota_qualifications', [
            'survey_id' => $survey->id,
            'question_id' => '701',
            'answer_code' => '1',
            'total_quota_count' => 60,
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-survey-progress', ['surveyId' => 'QSnoUStJDXiANB']))
            ->assertOk()
            ->assertJsonPath('data.progress.completes', 15);

        $this->actingAs($user)
            ->putJson(route('api.aa-survey-redirects', ['surveyId' => 'QSnoUStJDXiANB']), [
                'complete' => 'https://example.test/c2s?ccode=[respondent_id]&status=1',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    public function test_audience_align_survey_controller_paginates_large_datasets_and_reuses_cache(): void
    {
        if (! Schema::hasTable('api_countries') || ! Schema::hasTable('api_languages')) {
            $this->markTestSkipped('api_countries / api_languages tables have not been migrated.');
        }

        $project = Project::create([
            'name' => 'Audience Align Bulk',
            'client_name' => 'Audience Align',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'https://api.audience-align.com/supply-v1',
            'supplier_id' => 'aa_bulk_acc',
            'supplier_token' => 'aa_bulk_key',
            'status' => 1,
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'https://api.audience-align.com/supply-v1/authorization/token' => Http::response([
                'status' => true,
                'hash' => 'aa_bulk_hash',
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/allocated_surveys*' => Http::response([
                'resultCount' => 2,
                'surveys' => [
                    ['surveyId' => 'AA-P1', 'surveyName' => 'Survey Page 1'],
                    ['surveyId' => 'AA-P2', 'surveyName' => 'Survey Page 2'],
                ],
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_qualifications' => Http::response([
                'qualifications' => [],
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_quotas' => Http::response([
                'quotas' => [],
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-survey-sync', ['per_page' => 1, 'page' => 1]))
            ->assertOk()
            ->assertJsonPath('synced_on_page', 1)
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('has_more_pages', true);

        $this->assertDatabaseHas('surveys', [
            'project_id' => 'AA-P1',
            'api_project_id' => $project->id,
        ]);
        $this->assertDatabaseMissing('surveys', [
            'project_id' => 'AA-P2',
            'api_project_id' => $project->id,
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-survey-sync', ['per_page' => 1, 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('synced_on_page', 1)
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('has_more_pages', false);

        $this->assertDatabaseHas('surveys', [
            'project_id' => 'AA-P2',
            'api_project_id' => $project->id,
        ]);

        // allocated_surveys was only fetched once on page 1; page 2 reused the 10-minute cache.
        Http::assertSentCount(1 + 1 + (2 * 2) + (2 * 2));
    }

    public function test_dashboard_displays_audience_align_sync_urls_for_admin(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('api.aa-country-sync'))
            ->assertSee(route('api.aa-lang-sync'))
            ->assertSee(route('api.aa-qualification-sync'))
            ->assertSee(route('api.aa-survey-sync'));
    }

    public function test_audience_align_survey_quotas_persist_localized_criteria_and_display_items(): void
    {
        $project = Project::create([
            'name' => 'Audience Align Quotas',
            'client_name' => 'Audience Align',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'https://api.audience-align.com/supply-v1',
            'supplier_id' => 'aa_quota_acc',
            'supplier_token' => 'aa_quota_key',
            'status' => 1,
        ]);

        $country = Country::create([
            'name' => 'Quota Country',
            'short_name' => 'QC',
            'iso_code' => 'QTC',
            'code' => '998',
        ]);
        $english = Language::create([
            'name' => 'Quota English',
            'short_name' => 'en',
        ]);

        \App\Models\Question::create([
            'project_id' => $project->id,
            'question_id' => '42',
            'country_id' => $country->id,
            'language_id' => $english->id,
            'title' => 'GENDER',
            'question' => 'What is your gender?',
            'mapped_options' => [
                '1' => ['option_text' => 'Male', 'conditionCode' => '1'],
                '2' => ['option_text' => 'Female', 'conditionCode' => '2'],
            ],
            'control_type_id' => 1,
        ]);

        $survey = Survey::create([
            'project_id' => '900555',
            'api_project_id' => $project->id,
            'project_code' => 'AA-QUOTA-1',
            'project_name' => 'AA Quota Test Survey',
            'country_id' => $country->id,
            'language_id' => $english->id,
            'cpi' => 2.0,
            'status' => 'Live',
        ]);

        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'SuperAdmin']);
        $permission = \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view-surveys']);
        $role->givePermissionTo($permission);
        $user->assignRole($role);

        Http::fake([
            'https://api.audience-align.com/supply-v1/authorization/token' => Http::response([
                'status' => true,
                'hash' => 'aa_quota_hash',
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_quotas' => Http::response([
                'surveyQuotas' => [
                    [
                        'quotaId' => 'CELL-ALPHA',
                        'quotaName' => 'Male Cell',
                        'requiredCount' => 40,
                        'completedCount' => 7,
                        'criteria' => [
                            [
                                'qualificationId' => 42,
                                'conditionCodes' => ['1'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-survey-quotas', ['surveyId' => '900555', 'supplier_id' => $project->id]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('items.0.question_id', 42)
            ->assertJsonPath('items.0.option', 'Male (1)')
            ->assertJsonPath('items.0.completed_count', 7)
            ->assertJsonPath('items.0.total_quota_count', 40);

        $this->assertDatabaseHas('survey_quota_qualifications', [
            'survey_id' => $survey->id,
            'project_id' => $project->id,
            'question_id' => 42,
            'answer_code' => '1',
            'answer_text' => 'Male',
            'total_qualification_count' => 7,
            'total_quota_count' => 40,
        ]);

        $survey->load(['surveyQuotaQualifications', 'supplier']);
        $items = $survey->resolveQuotaQualificationDisplayItems();
        $this->assertCount(1, $items);
        $this->assertSame('Q42 (GENDER) - Male (1) - (7/40)', $items->first()['line']);
    }

    public function test_survey_qualifications_cell_renders_show_more_for_extra_questions_and_options(): void
    {
        $project = Project::create([
            'name' => 'Audience Align Show More',
            'client_name' => 'Audience Align',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'https://api.audience-align.com/supply-v1',
            'supplier_id' => 'aa_more_acc',
            'supplier_token' => 'aa_more_key',
            'status' => 1,
        ]);

        $language = Language::create([
            'name' => 'ShowMore English',
            'short_name' => 'en',
        ]);

        $country = Country::create([
            'name' => 'ShowMore Country',
            'short_name' => 'SM',
            'iso_code' => 'SMC',
            'code' => '999',
        ]);

        foreach (['101' => 7, '102' => 2, '103' => 2] as $qId => $optCount) {
            $options = [];
            for ($i = 1; $i <= $optCount; $i++) {
                $options[(string) $i] = ['option_text' => "Opt {$qId}-{$i}", 'conditionCode' => (string) $i];
            }

            \App\Models\Question::create([
                'project_id' => $project->id,
                'question_id' => $qId,
                'country_id' => $country->id,
                'language_id' => $language->id,
                'title' => "Q{$qId}",
                'question' => "Question {$qId}?",
                'mapped_options' => $options,
                'control_type_id' => 1,
            ]);
        }

        $survey = Survey::create([
            'project_id' => '900777',
            'api_project_id' => $project->id,
            'project_code' => 'AA-MORE-1',
            'project_name' => 'AA Show More Survey',
            'country_id' => $country->id,
            'language_id' => $language->id,
            'cpi' => 2.5,
            'status' => 'Live',
        ]);

        foreach (['101', '102', '103'] as $qId) {
            $survey->surveyQuestions()->create(['question_id' => $qId]);
        }
        $survey->load('surveyQuestions.surveyOption');

        $html = view('masters.partials.survey_qualifications_cell', ['survey' => $survey])->render();

        $this->assertStringContainsString('Question 101?', $html);
        $this->assertStringContainsString('qual-more-options d-none', $html);
        $this->assertStringContainsString('Show more (+2)', $html);
        $this->assertStringContainsString('qual-more-items d-none', $html);
        $this->assertStringContainsString('Show more (+1)', $html);
        $this->assertStringContainsString('Question 103?', $html);
    }

    public function test_survey_quota_qualifications_cell_renders_show_more_for_extra_quotas(): void
    {
        $project = Project::create([
            'name' => 'Audience Align Quota Show More',
            'client_name' => 'Audience Align',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'https://api.audience-align.com/supply-v1',
            'supplier_id' => 'aa_qmore_acc',
            'supplier_token' => 'aa_qmore_key',
            'status' => 1,
        ]);

        $language = Language::create([
            'name' => 'QuotaShowMore English',
            'short_name' => 'en',
        ]);

        $country = Country::create([
            'name' => 'QuotaShowMore Country',
            'short_name' => 'QM',
            'iso_code' => 'QMC',
            'code' => '998',
        ]);

        $survey = Survey::create([
            'project_id' => '900888',
            'api_project_id' => $project->id,
            'project_code' => 'AA-QMORE-1',
            'project_name' => 'AA Quota Show More Survey',
            'country_id' => $country->id,
            'language_id' => $language->id,
            'cpi' => 2.5,
            'status' => 'Live',
        ]);

        foreach (['1', '2', '3', '4', '5'] as $code) {
            \App\Models\SurveyQuotaQualification::create([
                'survey_id' => $survey->id,
                'project_id' => $project->id,
                'question_id' => 42,
                'answer_code' => $code,
                'answer_text' => "Option {$code}",
                'total_qualification_count' => 1,
                'total_quota_count' => 10,
            ]);
        }

        $survey->load(['surveyQuotaQualifications', 'supplier']);
        $html = view('masters.partials.survey_quota_qualifications_cell', ['survey' => $survey])->render();

        $this->assertStringContainsString('Option 1 (1)', $html);
        $this->assertStringContainsString('Option 3 (3)', $html);
        $this->assertStringContainsString('quota-more-items d-none', $html);
        $this->assertStringContainsString('Option 4 (4)', $html);
        $this->assertStringContainsString('Show more (+2)', $html);
        $this->assertStringContainsString('Quota Details', $html);
    }
}
