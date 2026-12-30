<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurveyProgress extends Model
{
    protected $table = 'aa_survey_progress';

    protected $fillable = [
        'survey_id',
        'status',
        'ir',
        'loi',
        'cpi',
        'completes_needed',
        'quota_calculation_type',
        'survey_entrants',
        'survey_completes',
        'entrant',
        'complete',
        'terminate',
        'over_quota',
        'drop_out',
        'median_loi',
        'terminate_loi',
        'epc',
        'conversion_rate',
        'drop_rate',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'ir' => 'integer',
            'loi' => 'integer',
            'cpi' => 'decimal:4',
            'completes_needed' => 'integer',
            'survey_entrants' => 'integer',
            'survey_completes' => 'integer',
            'entrant' => 'integer',
            'complete' => 'integer',
            'terminate' => 'integer',
            'over_quota' => 'integer',
            'drop_out' => 'integer',
            'median_loi' => 'integer',
            'terminate_loi' => 'integer',
            'epc' => 'decimal:4',
            'conversion_rate' => 'decimal:4',
            'drop_rate' => 'decimal:4',
            'raw_payload' => 'array',
        ];
    }

    public static function parsePercentage(int|float|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $cleaned = trim(str_replace('%', '', (string) $value));

        return is_numeric($cleaned) ? number_format((float) $cleaned, 4, '.', '') : null;
    }

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class, 'survey_id', 'project_id');
    }
}
