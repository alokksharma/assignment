<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Language;
use App\Models\Project;
use App\Models\Question;
use App\Models\Survey;
use App\Models\SurveyProgress;
use App\Models\SurveyQuotaQualification;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorProjectAssign;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AudienceAlignApiSyncControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function requiresStringSurveyProjectId(): void
    {
        if (! Schema::hasTable('api_countries') || ! Schema::hasTable('api_languages')) {
            $this->markTestSkipped('api_countries / api_languages tables have not been migrated.');
        }

        $col = DB::selectOne("SHOW COLUMNS FROM surveys WHERE Field = 'project_id'");
        $type = strtolower((string) ($col->Type ?? ''));
        if (! str_contains($type, 'char') && ! str_contains($type, 'text')) {
            $this->markTestSkipped('surveys.project_id has not been migrated to string on the test database.');
        }
    }

    public function test_sync_surveys_qualifications_and_quotas_from_gmro_aa_feed(): void
    {
        $this->requiresStringSurveyProjectId();

        $supplier = Project::create([
            'name' => 'Audience Align Feed',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_feed_acc',
            'supplier_token' => 'test_bearer_token',
            'status' => 1,
        ]);

        // Local primary keys intentionally differ from remote (64 and 7)
        $japan = Country::firstOrCreate(
            ['short_name' => 'JP'],
            ['name' => 'Japan', 'iso_code' => 'JPN', 'code' => '81']
        );
        $japanese = Language::firstOrCreate(
            ['short_name' => 'ja'],
            ['name' => 'Japanese']
        );

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/surveys?*' => Http::response([
                'status' => true,
                'data' => [
                    [
                        'survey_id' => 'QR5RQzBCNrH3RJTB',
                        'buyer_code' => 'ALGN101',
                        'survey_code' => 'ALGN25407-JP',
                        'survey_name' => 'ALGN25407-JP-SP10434',
                        'country_id' => 105,
                        'language_id' => 8,
                        'study_type_id' => 5,
                        'vertical_id' => 17,
                        'status' => 'Live',
                        'collect_pii' => false,
                        'ir' => 30,
                        'loi' => 20,
                        'cpi' => 14,
                        'is_mobile_allowed' => true,
                        'is_tablet_allowed' => true,
                        'is_desktop_allowed' => true,
                        'completes_needed' => 5,
                        'quota_calculation_type' => 'Completes',
                        'survey_end_date' => '2026-12-28T23:59:59+00:00',
                        'survey_end_date_ms' => 1798502399000,
                        'audience_type' => 'B2B',
                        'live_link' => 'https://surveys.audience-align.com/survey/supplier-auth?url=1&uid=[respondent_id]',
                        'test_link' => 'https://surveys.audience-align.com/survey/supplier-auth?url=0&uid=[respondent_id]',
                        'last_synced_at' => '2026-12-27T12:53:31+00:00',
                        'country' => [
                            'id' => 123,
                            'api_id' => 9,
                            'country_id' => 64,
                            'api_country_id' => '105',
                            'country' => [
                                'id' => 64,
                                'name' => 'Japan',
                                'short_name' => 'JP',
                                'iso_code' => 'JPN',
                                'code' => '81',
                            ],
                        ],
                        'language' => [
                            'id' => 36,
                            'api_id' => 9,
                            'language_id' => 7,
                            'api_language_id' => '8',
                            'language' => [
                                'id' => 7,
                                'name' => 'Japanese',
                                'short_name' => 'ja',
                            ],
                        ],
                        'updated_at' => '2026-12-27T12:53:31+00:00',
                    ],
                ],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 15,
                    'total' => 1,
                ],
                'message' => '',
            ], 200),
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/surveys/QR5RQzBCNrH3RJTB/qualifications' => Http::response([
                'status' => true,
                'data' => [
                    [
                        'survey_id' => 'QR5RQzBCNrH3RJTB',
                        'qualification_id' => 42,
                        'name' => 'AGE',
                        'question_text' => 'あなたの年齢',
                        'question_type' => 'Numeric - Open-end',
                        'status' => 'Active',
                        'range_sets' => [
                            ['from' => 25, 'to' => 75],
                        ],
                        'conditions' => null,
                    ],
                    [
                        'survey_id' => 'QR5RQzBCNrH3RJTB',
                        'qualification_id' => 43,
                        'name' => 'GENDER',
                        'question_text' => 'あなたは...？',
                        'question_type' => 'Single Punch',
                        'status' => 'Active',
                        'range_sets' => null,
                        'conditions' => [
                            ['conditionCode' => 1, 'conditionName' => '男性', 'validCondition' => true],
                            ['conditionCode' => 2, 'conditionName' => '女性', 'validCondition' => false],
                        ],
                    ],
                ],
                'meta' => ['total' => 2],
            ], 200),
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/surveys/QR5RQzBCNrH3RJTB/quotas' => Http::response([
                'status' => true,
                'data' => [
                    [
                        'survey_id' => 'QR5RQzBCNrH3RJTB',
                        'qualification_id' => 42,
                        'criteria_type' => 'array',
                        'criteria' => [
                            ['conditionCode' => '25-75', 'requiredCount' => 5, 'remainingCount' => 4],
                        ],
                    ],
                    [
                        'survey_id' => 'QR5RQzBCNrH3RJTB',
                        'qualification_id' => 43,
                        'criteria_type' => 'array',
                        'criteria' => [
                            ['conditionCode' => 1, 'requiredCount' => 5, 'remainingCount' => 2],
                        ],
                    ],
                ],
                'meta' => ['total' => 2],
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-feed.surveys', ['supplier_id' => $supplier->id]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('synced_on_page', 1)
            ->assertJsonPath('request_count', 1);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer test_bearer_token')
                && str_contains($request->url(), '/surveys/QR5RQzBCNrH3RJTB/qualifications');
        });
        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer test_bearer_token')
                && str_contains($request->url(), '/surveys/QR5RQzBCNrH3RJTB/quotas');
        });

        $survey = Survey::where('project_id', 'QR5RQzBCNrH3RJTB')
            ->where('api_project_id', $supplier->id)
            ->firstOrFail();

        $this->assertSame(64, (int) $survey->country_id);
        $this->assertSame(7, (int) $survey->language_id);
        $this->assertSame('Mobile,Tablet,Desktop', $survey->device_type);
        $this->assertSame('2026-12-28', $survey->project_end_date);
        $this->assertSame(5, (int) $survey->quota);

        $this->assertDatabaseHas('questions', [
            'project_id' => $supplier->id,
            'question_id' => '42',
            'language_id' => 7,
            'title' => 'AGE',
            'control_type_id' => 6,
            'from_range' => 25,
            'to_range' => 75,
        ]);

        $this->assertDatabaseHas('survey_quota_qualifications', [
            'survey_id' => $survey->id,
            'project_id' => $supplier->id,
            'question_id' => 43,
            'answer_code' => '1',
            'answer_text' => '男性',
            'total_qualification_count' => 3,
            'total_quota_count' => 5,
        ]);
    }

    public function test_individual_survey_qualifications_and_quotas_routes_sync_and_return_json(): void
    {
        $this->requiresStringSurveyProjectId();

        $supplier = Project::create([
            'name' => 'AA Individual Sync',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_ind_acc',
            'supplier_token' => 'test_bearer_token',
            'status' => 1,
        ]);

        $country = Country::firstOrCreate(['short_name' => 'JP'], ['name' => 'Japan', 'iso_code' => 'JPN', 'code' => '81']);
        $language = Language::firstOrCreate(['short_name' => 'ja'], ['name' => 'Japanese']);

        $survey = Survey::create([
            'project_id' => 'QR5RQzBCNrH3RJTB',
            'api_project_id' => $supplier->id,
            'project_code' => 'ALGN25407-JP',
            'project_name' => 'ALGN25407-JP-SP10434',
            'country_id' => $country->id,
            'language_id' => $language->id,
            'status' => 'Live',
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/surveys/QR5RQzBCNrH3RJTB/qualifications' => Http::response([
                'status' => true,
                'data' => [
                    [
                        'survey_id' => 'QR5RQzBCNrH3RJTB',
                        'qualification_id' => 43,
                        'name' => 'GENDER',
                        'question_text' => 'あなたは...？',
                        'question_type' => 'Single Punch',
                        'status' => 'Active',
                        'conditions' => [
                            ['conditionCode' => 1, 'conditionName' => '男性', 'validCondition' => true],
                        ],
                    ],
                ],
                'meta' => ['total' => 1],
            ], 200),
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/surveys/QR5RQzBCNrH3RJTB/quotas' => Http::response([
                'status' => true,
                'data' => [
                    [
                        'survey_id' => 'QR5RQzBCNrH3RJTB',
                        'qualification_id' => 43,
                        'criteria_type' => 'array',
                        'criteria' => [
                            ['conditionCode' => 1, 'requiredCount' => 5, 'remainingCount' => 5],
                        ],
                    ],
                ],
                'meta' => ['total' => 1],
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-feed.survey-qualifications', ['surveyId' => 'QR5RQzBCNrH3RJTB', 'supplier_id' => $supplier->id]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('synced_count', 1);

        $this->actingAs($user)
            ->getJson(route('api.aa-feed.survey-quotas', ['surveyId' => 'QR5RQzBCNrH3RJTB', 'supplier_id' => $supplier->id]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('synced_count', 1)
            ->assertJsonPath('items.0.question_id', 43)
            ->assertJsonPath('items.0.option', '男性 (1)');
    }

    public function test_login_and_set_token_updates_aaa_supplier_token(): void
    {
        $supplier = Project::create([
            'name' => 'Audience Align API AAA',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AAA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_feed_acc',
            'supplier_token' => 'stale_token',
            'status' => 1,
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/login' => Http::response([
                'status' => true,
                'token' => '5|freshSanctumLoginToken',
            ], 200),
        ]);

        $this->actingAs($user)
            ->postJson(route('api.aa-feed.login-token'))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('code', 'AAA')
            ->assertJsonPath('token_updated', true);

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request->url() === 'http://gmroapi.globalmr-online.com/public/index.php/api/v1/login'
                && str_contains((string) $request->body(), 'superadmin@example.com')
                && str_contains((string) $request->body(), 'password');
        });

        $this->assertSame('5|freshSanctumLoginToken', $supplier->fresh()->supplier_token);
    }

    public function test_unauthenticated_response_triggers_login_token_refresh_and_retries_sync(): void
    {
        $this->requiresStringSurveyProjectId();

        $supplier = Project::create([
            'name' => 'Audience Align API AAA',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AAA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_feed_acc',
            'supplier_token' => 'expired_token',
            'status' => 1,
        ]);

        $country = Country::firstOrCreate(['short_name' => 'JP'], ['name' => 'Japan', 'iso_code' => 'JPN', 'code' => '81']);
        $language = Language::firstOrCreate(['short_name' => 'ja'], ['name' => 'Japanese']);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        $surveysAttempts = 0;

        Http::fake(function ($request) use (&$surveysAttempts, $country, $language) {
            $url = $request->url();

            if ($url === 'http://gmroapi.globalmr-online.com/public/index.php/api/v1/login') {
                return Http::response([
                    'status' => true,
                    'access_token' => 'new_valid_token_999',
                ], 200);
            }

            if (str_contains($url, '/surveys?') || str_ends_with($url, '/surveys')) {
                $surveysAttempts++;
                if ($surveysAttempts === 1) {
                    return Http::response(['message' => 'Unauthenticated.'], 401);
                }

                return Http::response([
                    'status' => true,
                    'data' => [
                        [
                            'survey_id' => 'QR5RQzBCNrH3RJTB',
                            'survey_code' => 'ALGN25407-JP',
                            'survey_name' => 'ALGN25407-JP-SP10434',
                            'status' => 'Live',
                            'country' => ['country_id' => $country->id],
                            'language' => ['language_id' => $language->id],
                        ],
                    ],
                    'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 1],
                ], 200);
            }

            return Http::response(['status' => true, 'data' => []], 200);
        });

        $this->actingAs($user)
            ->getJson(route('api.aa-feed.surveys'))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('synced_on_page', 1);

        $this->assertSame(2, $surveysAttempts);
        $this->assertSame('new_valid_token_999', $supplier->fresh()->supplier_token);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/surveys')
                && $request->hasHeader('Authorization', 'Bearer new_valid_token_999');
        });
    }

    public function test_artisan_command_refresh_token_flag_updates_aaa_token(): void
    {
        $this->requiresStringSurveyProjectId();

        $supplier = Project::create([
            'name' => 'Audience Align API AAA',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AAA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_feed_acc',
            'supplier_token' => 'old_cmd_token',
            'status' => 1,
        ]);

        Http::fake([
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/login' => Http::response([
                'status' => true,
                'data' => ['token' => 'cmd_fresh_token_123'],
            ], 200),
            'http://gmroapi.globalmr-online.com/public/index.php/api/v1/surveys*' => Http::response([
                'status' => true,
                'data' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0],
            ], 200),
        ]);

        $this->artisan('aa-feed:sync', [
            '--refresh-token' => true,
            '--max_pages' => 1,
            '--skip-sub-resources' => true,
        ])->assertSuccessful();

        $this->assertSame('cmd_fresh_token_123', $supplier->fresh()->supplier_token);
    }

    public function test_surveys_page_displays_client_survey_progress_column(): void
    {
        $this->requiresStringSurveyProjectId();
        if (! Schema::hasTable('aa_survey_progress')) {
            $this->markTestSkipped('aa_survey_progress table has not been migrated on the test database.');
        }

        $supplier = Project::create([
            'name' => 'Audience Align API AAA',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AAA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_feed_acc',
            'supplier_token' => 'test_token',
            'status' => 1,
        ]);

        $country = Country::firstOrCreate(['short_name' => 'US'], ['name' => 'United States', 'iso_code' => 'USA', 'code' => '1']);
        $language = Language::firstOrCreate(['short_name' => 'en'], ['name' => 'English']);

        Survey::create([
            'project_id' => 'QR5RQzPROG12345',
            'api_project_id' => $supplier->id,
            'project_code' => 'ALGN99901',
            'project_name' => 'Progress Test Survey',
            'country_id' => $country->id,
            'language_id' => $language->id,
            'status' => 'Live',
            'cpi' => 999999,
        ]);

        SurveyProgress::create([
            'survey_id' => 'QR5RQzPROG12345',
            'status' => 'Live',
            'ir' => 42,
            'loi' => 14,
            'completes_needed' => 35,
            'survey_entrants' => 128,
            'survey_completes' => 19,
        ]);

        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'SuperAdmin']);
        $permission = Permission::firstOrCreate(['name' => 'view-surveys']);
        $role->givePermissionTo($permission);
        $user->assignRole($role);

        $this->actingAs($user)
            ->get(route('surveys', ['q' => 'QR5RQzPROG12345']))
            ->assertOk()
            ->assertSee('Client Survey Progress')
            ->assertSee('42%')
            ->assertSee('14 min')
            ->assertSee('Completes Needed:')
            ->assertSee('35')
            ->assertSee('Survey Entrants:')
            ->assertSee('128')
            ->assertSee('Survey Completes:')
            ->assertSee('19');
    }

    public function test_survey_project_and_vendor_assign_list_display_remaining_columns(): void
    {
        $this->requiresStringSurveyProjectId();
        if (! Schema::hasTable('aa_survey_progress')) {
            $this->markTestSkipped('aa_survey_progress table has not been migrated on the test database.');
        }

        $supplier = Project::create([
            'name' => 'Audience Align API AAA',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AAA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_feed_acc',
            'supplier_token' => 'test_token',
            'status' => 1,
        ]);

        $country = Country::firstOrCreate(['short_name' => 'US'], ['name' => 'United States', 'iso_code' => 'USA', 'code' => '1']);
        $language = Language::firstOrCreate(['short_name' => 'en'], ['name' => 'English']);

        $survey = Survey::create([
            'project_id' => 'QR5RQzREM99999',
            'api_project_id' => $supplier->id,
            'project_code' => 'ALGN99999',
            'project_name' => 'Remaining Columns Test Survey',
            'country_id' => $country->id,
            'language_id' => $language->id,
            'status' => 'Live',
            'cpi' => 999999,
        ]);

        SurveyQuotaQualification::create([
            'survey_id' => $survey->id,
            'project_id' => $supplier->id,
            'question_id' => 43,
            'answer_code' => '1',
            'answer_text' => 'Male',
            'total_qualification_count' => 4,
            'total_quota_count' => 10,
        ]);

        SurveyProgress::create([
            'survey_id' => 'QR5RQzREM99999',
            'status' => 'Live',
            'ir' => 55,
            'loi' => 12,
            'completes_needed' => 40,
            'survey_entrants' => 90,
            'survey_completes' => 22,
        ]);

        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'SuperAdmin']);
        $role->givePermissionTo([
            Permission::firstOrCreate(['name' => 'view-surveys-projects']),
            Permission::firstOrCreate(['name' => 'view-vendor-assign-projects']),
        ]);
        $user->assignRole($role);

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'vendor_id' => 'V-99999',
            'currency' => 1,
        ]);

        VendorProjectAssign::create([
            'vendor_id' => $vendor->id,
            'survey_id' => $survey->id,
            'project_vendor_id' => 'V-99999_' . $survey->id,
            'three_as_project_id' => $survey->survey_code,
            'temp_cpi' => 5.00,
        ]);

        $this->actingAs($user)
            ->get(route('survey.project', ['q' => 'QR5RQzREM99999']))
            ->assertOk()
            ->assertSee('Demographics/Qualification Set')
            ->assertSee('Quota Qualifications/Details')
            ->assertSee('Client Survey Progress')
            ->assertSee('Male (1)')
            ->assertSee('55%')
            ->assertSee('12 min')
            ->assertSee('90')
            ->assertSee('22');

        $this->actingAs($user)
            ->get(route('vendor.project.assign.list', ['q' => 'QR5RQzREM99999']))
            ->assertOk()
            ->assertSee('Demographics/Qualification Set');
    }

    public function test_sync_surveys_pools_sub_resources_handles_401_once_and_avoids_duplicate_rows_on_resync(): void
    {
        $this->requiresStringSurveyProjectId();

        $supplier = Project::create([
            'name' => 'Audience Align API AAA',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AAA',
            'url' => 'http://gmroapi.globalmr-online.com/public/index.php/api/v1',
            'supplier_id' => 'aa_feed_acc',
            'supplier_token' => 'expired_sub_token',
            'status' => 1,
        ]);

        $country = Country::firstOrCreate(['short_name' => 'JP'], ['name' => 'Japan', 'iso_code' => 'JPN', 'code' => '81']);
        $language = Language::firstOrCreate(['short_name' => 'ja'], ['name' => 'Japanese']);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        $loginCalls = 0;

        Http::fake(function ($request) use (&$loginCalls, $country, $language) {
            $url = $request->url();

            if ($url === 'http://gmroapi.globalmr-online.com/public/index.php/api/v1/login') {
                $loginCalls++;

                return Http::response(['status' => true, 'token' => 'pooled_fresh_token'], 200);
            }

            if (str_contains($url, '/surveys/QR5RPOOL1/qualifications')) {
                if ($request->header('Authorization')[0] === 'Bearer expired_sub_token') {
                    return Http::response(['message' => 'Unauthenticated.'], 401);
                }

                return Http::response([
                    'status' => true,
                    'data' => [
                        [
                            'survey_id' => 'QR5RPOOL1',
                            'qualification_id' => 43,
                            'name' => 'GENDER',
                            'question_text' => 'Gender?',
                            'question_type' => 'Single Punch',
                            'status' => 'Active',
                            'conditions' => [
                                ['conditionCode' => 1, 'conditionName' => 'Male', 'validCondition' => true],
                                ['conditionCode' => 2, 'conditionName' => 'Female', 'validCondition' => true],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, '/surveys/QR5RPOOL1/quotas')) {
                if ($request->header('Authorization')[0] === 'Bearer expired_sub_token') {
                    return Http::response(['message' => 'Unauthenticated.'], 401);
                }

                return Http::response([
                    'status' => true,
                    'data' => [
                        [
                            'survey_id' => 'QR5RPOOL1',
                            'qualification_id' => 43,
                            'criteria_type' => 'array',
                            'criteria' => [
                                ['conditionCode' => 1, 'requiredCount' => 10, 'remainingCount' => 7],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, '/surveys')) {
                return Http::response([
                    'status' => true,
                    'data' => [
                        [
                            'survey_id' => 'QR5RPOOL1',
                            'survey_code' => 'POOL-001',
                            'survey_name' => 'Pooled Survey',
                            'status' => 'Live',
                            'completes_needed' => 10,
                            'country' => ['country_id' => $country->id],
                            'language' => ['language_id' => $language->id],
                        ],
                    ],
                    'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 1],
                ], 200);
            }

            return Http::response(['status' => true, 'data' => []], 200);
        });

        $this->actingAs($user)
            ->getJson(route('api.aa-feed.surveys', ['supplier_id' => $supplier->id]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('synced_on_page', 1);

        $this->assertSame(1, $loginCalls);
        $this->assertSame('pooled_fresh_token', $supplier->fresh()->supplier_token);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->actingAs($user)
            ->getJson(route('api.aa-feed.surveys', ['supplier_id' => $supplier->id]))
            ->assertOk();

        $secondSyncQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $survey = Survey::where('project_id', 'QR5RPOOL1')
            ->where('api_project_id', $supplier->id)
            ->firstOrFail();

        $this->assertSame(1, $survey->surveyQuestions()->count());
        $this->assertSame(2, $survey->surveyQuestions()->first()->surveyOption()->count());
        $this->assertSame(1, SurveyQuotaQualification::where('survey_id', $survey->id)->count());
        $this->assertSame(1, Question::where('project_id', $supplier->id)->where('question_id', '43')->where('language_id', $language->id)->count());
        $this->assertSame(10, (int) $survey->surveyQuestions()->first()->surveyOption()->where('option', '1')->value('option_quota'));
        $this->assertLessThan(20, $secondSyncQueryCount);
    }
}
