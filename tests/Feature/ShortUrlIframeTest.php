<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Survey;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShortUrlIframeTest extends TestCase
{
    public function test_s2c_can_render_target_url_in_iframe_when_requested(): void
    {
        $country = Country::create([
            'name' => 'India',
            'short_name' => 'IN',
            'iso_code' => 'IND',
            'code' => '356',
        ]);

        $survey = Survey::create([
            'project_id' => 999,
            'project_code' => 'PROJ-999',
            'project_name' => 'Iframe Survey',
            'status' => 'Live',
            'country_id' => $country->id,
            'device_type' => 'Desktop',
            'live_url' => 'https://example.com/live?user=[identifier]',
            'test_url' => 'https://example.com/test?user=[identifier]',
        ]);

        Http::fake([
            'http://ip-api.com/json/*' => Http::response([
                'country' => 'India',
                'city' => 'Delhi',
                'lat' => 28.6139,
                'lon' => 77.2090,
            ], 200),
        ]);

        $response = $this->get('/s2c?3ASPID=' . $survey->survey_code . '&country=India&ccode=panelist-123&link=live&iframe=1');

        $response->assertOk();
        $response->assertSee('https://example.com/live?user=');
        $response->assertSee('iframe');
    }
}
