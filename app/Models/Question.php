<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'mapped_options' => 'array',
    ];

    public function options()
    {
        return $this->belongsTo(SurveyQuestionOption::class, 'question_id', 'question_id');
    }

    public function scopeForSearch($query, $search)
    {
        return $query->where('question', 'like', "%{$search}%");
    }

    /**
     * Normalize mapped_options payloads into a flat [code => label] map.
     */
    public static function extractMappedOptionLabels(mixed $mappedOptions): array
    {
        if (is_string($mappedOptions)) {
            $mappedOptions = json_decode($mappedOptions, true) ?? [];
        }

        if (! is_array($mappedOptions)) {
            return [];
        }

        $labels = [];
        foreach ($mappedOptions as $key => $value) {
            if (is_array($value)) {
                $code = trim((string) ($value['conditionCode'] ?? $value['AnswerCode'] ?? $value['optionId'] ?? $value['id'] ?? $value['code'] ?? $key));
                $label = trim((string) ($value['option_text'] ?? $value['AnswerText'] ?? $value['text'] ?? $value['label'] ?? $value['option'] ?? ''));
            } else {
                $code = trim((string) $key);
                $label = trim((string) $value);
            }

            if ($code !== '' && $label !== '') {
                $labels[$code] = $label;
            }
        }

        return $labels;
    }
}
