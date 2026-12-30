<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Survey extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function questions()
    {
        return $this->belongsToMany(
            Question::class,
            'survey_questions',
            'survey_id',
            'question_id',
            'id',
            'question_id'
        );
    }

    public function scopeWithQuestions()
    {
        return $this->questions
            ->where('project_id', $this->api_project_id)
            ->where('language_id', $this->language_id)
            ->values();
    }

    public function surveyQuestions()
    {
        return $this->hasMany(SurveyQuestion::class, 'survey_id');
    }

    public function surveyQuotaQualifications()
    {
        return $this->hasMany(SurveyQuotaQualification::class, 'survey_id');
    }

    public function country()
    {
         return $this->belongsTo(Country::class, 'country_id', 'id');
    }

    public function supplier()
    {
         return $this->belongsTo(Project::class, 'api_project_id', 'id');
    }

    public function language()
    {
        return $this->belongsTo(Language::class, 'language_id', 'id');
    }

    public function worldLanguage()
    {
        return $this->belongsTo(WorldLanguage::class, 'language_id', 'language_id');
    }

    public function demographics()
    {
        return $this->hasManyThrough(
            Demographic::class,
            WorldLanguage::class,
            'language_id',
            'world_language_id',
            'language_id',
            'id'
        )->select([
            'demographics.id',
            'demographics.world_language_id',
            'demographics.demographic_name',
            'demographics.question_id',
            'demographics.question_text',
            'demographics.question_type',
            'demographics.answer_codes',
        ]);
    }

    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        if (blank($search)) {
            return $query;
        }

        return $query->where(function ($q) use ($search) {

            $q->where('project_name', 'like', "%{$search}%")
            ->orWhere('project_code', 'like', "%{$search}%")
            ->orWhere('project_id', 'like', "%{$search}%")
            ->orWhereRaw(
              "CONCAT('3AS_API-', DATE_FORMAT(created_at, '%m%Y'), '-', LPAD(id,4,'0')) LIKE ?",
              ["%{$search}%"]
          )
            ->orWhereHas('language', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        });
    }

    protected function getSurveyCodeAttribute()
    {

        return '3AS_API' . '-' .
            optional($this->created_at)->format('mY') . '-' .
            str_pad($this->id, 4, '0', STR_PAD_LEFT);

    }

    public function progress(): HasOne
    {
        return $this->hasOne(SurveyProgress::class, 'survey_id', 'project_id');
    }

    public function vendorProjectAssign()
    {
        return $this->hasMany(VendorProjectAssign::class, 'survey_id');

    }

    public function surveyQuestionWithOptions($projectId, $questionIds, $languageId = null)
    {
        if (empty($projectId) || empty($questionIds)) {
            return collect();
        }
        $questions = Question::where('project_id', $projectId);
                    if (!empty($languageId)) {
                        $questions->where('language_id', $languageId);
                    }
        $questions = $questions
                    ->whereIn('question_id', $questionIds)
                    ->get();
        return $questions;

    }

    /**
     * Resolve quota qualification display items for this survey using its language_id.
     */
    public function resolveQuotaQualificationDisplayItems()
    {
        $quotas = $this->surveyQuotaQualifications ?? collect();
        if ($quotas->isEmpty()) {
            return collect();
        }

        $questionIds = $quotas
            ->pluck('question_id')
            ->filter(fn ($id) => $id !== null && $id !== '' && (int) $id > 0)
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();

        $questionsById = $this->surveyQuestionWithOptions($this->api_project_id, $questionIds, $this->language_id)
            ->keyBy(fn ($q) => (string) $q->question_id);

        $isAA = strtoupper((string) ($this->supplier?->code ?? '')) === 'AA';

        return $quotas->map(function ($quota) use ($questionsById, $isAA) {
            $rawQid = $quota->question_id;
            $hasQuestionId = $rawQid !== null && $rawQid !== '' && (int) $rawQid > 0;
            $questionModel = $hasQuestionId ? $questionsById->get((string) $rawQid) : null;

            $mappedLabelByCode = [];
            $mapped = $questionModel?->mapped_options ?? [];
            if (is_string($mapped)) {
                $mapped = json_decode($mapped, true) ?? [];
            }
            if (is_array($mapped)) {
                foreach ($mapped as $k => $v) {
                    if (is_array($v)) {
                        $code = trim((string) ($v['conditionCode'] ?? $v['AnswerCode'] ?? $v['optionId'] ?? $v['id'] ?? $v['code'] ?? $k));
                        $label = trim((string) ($v['AnswerText'] ?? $v['option_text'] ?? $v['text'] ?? $v['label'] ?? $v['option'] ?? ''));
                    } else {
                        $code = trim((string) $k);
                        $label = trim((string) $v);
                    }
                    if ($code !== '' && $label !== '') {
                        $mappedLabelByCode[$code] = $label;
                    }
                }
            }

            $answerCode = trim((string) ($quota->answer_code ?? ''));
            $answerText = trim((string) ($quota->answer_text ?? ''));

            if ($answerCode !== '' && ($answerText === '' || $answerText === $answerCode) && isset($mappedLabelByCode[$answerCode])) {
                $answerText = $mappedLabelByCode[$answerCode];
            }

            $optionDisplay = '';
            if ($answerText !== '' && $answerCode !== '' && $answerText !== $answerCode && ! in_array($answerCode, ['quota'], true)) {
                $optionDisplay = "{$answerText} ({$answerCode})";
            } elseif ($answerText !== '') {
                $optionDisplay = $answerText;
            } elseif ($answerCode !== '') {
                $optionDisplay = $answerCode;
            }

            $questionLabel = '';
            if ($hasQuestionId) {
                $qTitle = trim((string) ($questionModel?->title ?? $questionModel?->question ?? ''));
                $questionLabel = $qTitle !== '' ? "Q{$rawQid} ({$qTitle})" : "Q{$rawQid}";
            }

            $qualificationCount = (int) ($quota->total_qualification_count ?? 0);
            $quotaCount = (int) ($quota->total_quota_count ?? 0);

            $parts = [];
            if ($questionLabel !== '') {
                $parts[] = $questionLabel;
            }
            if ($optionDisplay !== '') {
                $parts[] = $optionDisplay;
            }
            if ($isAA || $qualificationCount > 0 || $quotaCount > 0) {
                $parts[] = '(' . $qualificationCount . '/' . $quotaCount . ')';
            }

            return [
                'question_id' => $hasQuestionId ? (int) $rawQid : null,
                'question' => $questionLabel !== '' ? $questionLabel : 'Quota',
                'option' => $optionDisplay !== '' ? $optionDisplay : 'N/A',
                'completed_count' => $qualificationCount,
                'total_quota_count' => $quotaCount,
                'line' => implode(' - ', $parts),
            ];
        })->filter(fn ($item) => $item['line'] !== '')->values();
    }

}
