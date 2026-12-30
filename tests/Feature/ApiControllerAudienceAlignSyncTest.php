<?php

namespace Tests\Feature;

use App\Models\ApiCountry;
use App\Models\ApiLanguage;
use App\Models\Country;
use App\Models\Language;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiControllerAudienceAlignSyncTest extends TestCase
{
    use DatabaseTransactions;

    public function test_audience_align_country_and_language_sync_save_api_mappings(): void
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

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        $decoyCountry = Country::create([
            'name' => 'Decoy Country',
            'short_name' => 'DC',
            'iso_code' => 'DCY',
            'code' => '991',
        ]);
        $targetCountry = Country::create([
            'name' => 'Target Country',
            'short_name' => 'TC',
            'iso_code' => 'TCT',
            'code' => '992',
        ]);

        $decoyLanguage = Language::create([
            'name' => 'Decoy Language',
            'short_name' => 'dl',
        ]);
        $targetLanguage = Language::create([
            'name' => 'Target Language',
            'short_name' => 'tl',
        ]);

        Http::fake([
            'https://api.audience-align.com/supply-v1/authorization/token' => Http::response([
                'status' => true,
                'hash' => 'aa_hash_token',
            ], 200),
            'https://api.audience-align.com/supply-v1/definitions/country' => Http::response([
                'countries' => [
                    [
                        'countryId' => $decoyCountry->id,
                        'countryName' => 'Target Country',
                        'countryCode' => 'TC',
                        'iso3' => 'TCT',
                    ],
                ],
            ], 200),
            'https://api.audience-align.com/supply-v1/definitions/language' => Http::response([
                'languages' => [
                    [
                        'languageId' => $decoyLanguage->id,
                        'languageName' => 'Target Language (Target Country)',
                        'languageCode' => 'tl-TC',
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-country-sync'))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('updated_count', 1);

        $this->actingAs($user)
            ->getJson(route('api.aa-lang-sync'))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('updated_count', 1);

        $apiCountry = ApiCountry::where('api_id', $project->id)
            ->where('api_country_id', (string) $decoyCountry->id)
            ->first();
        $this->assertNotNull($apiCountry);
        $this->assertSame($targetCountry->id, $apiCountry->country_id);

        $apiLanguage = ApiLanguage::where('api_id', $project->id)
            ->where('api_language_id', (string) $decoyLanguage->id)
            ->first();
        $this->assertNotNull($apiLanguage);
        $this->assertSame($targetLanguage->id, $apiLanguage->language_id);
    }

    public function test_audience_align_language_sync_surfaces_http_status_and_message_on_failure(): void
    {
        Project::create([
            'name' => 'Audience Align',
            'client_name' => 'Audience Align',
            'billing_address' => 'Test Address',
            'code' => 'AA',
            'url' => 'https://api.audience-align.com/supply-v1',
            'supplier_id' => 'aa_account_id',
            'supplier_token' => 'aa_secret_key',
            'status' => 1,
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'https://api.audience-align.com/supply-v1/authorization/token' => Http::response([
                'status' => true,
                'hash' => 'aa_hash_token',
            ], 200),
            'https://api.audience-align.com/supply-v1/definitions/language' => Http::response([
                'status' => false,
                'message' => 'Rate limit exceeded: max 1 call per 10 minutes.',
            ], 429),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-lang-sync'))
            ->assertStatus(500)
            ->assertJsonPath('status', false)
            ->assertJsonFragment([
                'message' => 'Unable to fetch Audience-Align languages (HTTP 429): Rate limit exceeded: max 1 call per 10 minutes.',
            ]);
    }

    public function test_audience_align_qualification_sync_saves_into_questions_table(): void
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
            'name' => 'Qual Country',
            'short_name' => 'QC',
            'iso_code' => 'QCT',
            'code' => '993',
        ]);
        $language = Language::create([
            'name' => 'Qual Language',
            'short_name' => 'ql',
        ]);

        ApiCountry::create([
            'api_id' => $project->id,
            'api_country_id' => '77',
            'country_id' => $country->id,
        ]);
        ApiLanguage::create([
            'api_id' => $project->id,
            'api_language_id' => '88',
            'language_id' => $language->id,
        ]);

        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'SuperAdmin']));

        Http::fake([
            'https://api.audience-align.com/supply-v1/authorization/token' => Http::response([
                'status' => true,
                'hash' => 'aa_qual_hash',
            ], 200),
            'https://api.audience-align.com/supply-v1/definitions/qualification*' => Http::response([
                'qualifications' => [
                    [
                        'qualificationId' => 501,
                        'name' => 'GENDER',
                        'title' => 'What is your gender?',
                        'type' => 'SingleSelect',
                        'conditions' => [
                            ['conditionCode' => '1', 'text' => 'Male'],
                            ['conditionCode' => '2', 'text' => 'Female'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('api.aa-qualification-sync', ['countryId' => 77, 'languageId' => 88]))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('updated_count', 1);

        $this->assertDatabaseHas('questions', [
            'project_id' => $project->id,
            'question_id' => '501',
            'country_id' => $country->id,
            'language_id' => $language->id,
            'title' => 'GENDER',
            'question' => 'What is your gender?',
            'control_type_id' => 1,
        ]);
    }
}
