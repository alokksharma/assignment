<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiExplorerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_view_api_explorer_page(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        $this->actingAs($user)
            ->get(route('api.explorer'))
            ->assertOk()
            ->assertSee('API Result Fetcher')
            ->assertSee('AA Definitions - Qualifications')
            ->assertSee('AA Surveys - Allocated Surveys')
            ->assertSee('Zamplia - Get Demographics');
    }

    public function test_vendor_cannot_access_api_explorer(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'Vendor']));

        $this->actingAs($user)
            ->get(route('api.explorer'))
            ->assertForbidden();
    }

    public function test_api_explorer_validates_required_parameters(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        $this->actingAs($user)
            ->postJson(route('api.explorer.fetch'), [
                'endpoint_key' => 'aa_qualifications',
                'params' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['countryId', 'languageId']);
    }

    public function test_api_explorer_fetches_aa_qualifications_and_survey_quotas_with_parameters(): void
    {
        $aaProject = Project::create([
            'name' => 'AA Explorer Project',
            'client_name' => 'AA Client',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'https://api.audience-align.com/supply-v1',
            'supplier_id' => 'aa_exp_acc',
            'supplier_token' => 'aa_exp_secret',
            'status' => 1,
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'https://api.audience-align.com/supply-v1/authorization/token' => Http::response([
                'status' => true,
                'hash' => 'aa_exp_token',
            ], 200),
            'https://api.audience-align.com/supply-v1/definitions/qualification*' => Http::response([
                'qualifications' => [
                    [
                        'qualificationId' => 42,
                        'name' => 'AGE',
                        'title' => 'What is your age?',
                        'type' => 'Numeric',
                    ],
                ],
            ], 200),
            'https://api.audience-align.com/supply-v1/survey/survey_quotas' => Http::response([
                'quotas' => [
                    [
                        'quotaId' => 'Q-10',
                        'requiredCount' => 25,
                        'completedCount' => 4,
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->postJson(route('api.explorer.fetch'), [
                'endpoint_key' => 'aa_qualifications',
                'supplier_id' => $aaProject->id,
                'params' => [
                    'countryId' => '13',
                    'languageId' => '5',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('total_records', 1)
            ->assertJsonPath('records.0.name', 'AGE');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/definitions/qualification')
                && str_contains($request->url(), 'countryId=13')
                && str_contains($request->url(), 'languageId=5');
        });

        $this->actingAs($user)
            ->postJson(route('api.explorer.fetch'), [
                'endpoint_key' => 'aa_survey_quotas',
                'supplier_id' => $aaProject->id,
                'params' => [
                    'surveyId' => 'QRBa0vakl99zTW1F',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('total_records', 1)
            ->assertJsonPath('records.0.quotaId', 'Q-10');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/survey/survey_quotas')
                && $request->header('X-Survey-Id') === ['QRBa0vakl99zTW1F'];
        });
    }

    public function test_api_explorer_fetches_zamplia_demographics_with_language_id(): void
    {
        $zamProject = Project::create([
            'name' => 'ZAM Explorer Project',
            'client_name' => 'ZAM Client',
            'billing_address' => 'Test Address',
            'code' => 'ZAM',
            'url' => 'https://api.zamplia.test',
            'supplier_id' => 'zam_acc',
            'supplier_token' => 'zam_secret_key',
            'status' => 1,
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'https://api.zamplia.test/Attributes/GetDemoGraphics*' => Http::response([
                'result' => [
                    'data' => [
                        ['QuestionID' => 10, 'DemographicName' => 'GENDER'],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->postJson(route('api.explorer.fetch'), [
                'endpoint_key' => 'zam_demographics',
                'supplier_id' => $zamProject->id,
                'params' => [
                    'LanguageId' => '7',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('total_records', 1)
            ->assertJsonPath('records.0.DemographicName', 'GENDER');
    }
}
