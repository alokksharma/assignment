@php
    $surveyProgress = $survey?->progress;
@endphp

@if ($surveyProgress)
    <div class="small text-nowrap">
        <div><strong>IR:</strong> {{ $surveyProgress->ir !== null ? $surveyProgress->ir . '%' : 'N/A' }}</div>
        <div><strong>LOI:</strong> {{ $surveyProgress->loi !== null ? $surveyProgress->loi . ' min' : 'N/A' }}</div>
        <div><strong>Completes Needed:</strong> {{ $surveyProgress->completes_needed ?? 0 }}</div>
        <div><strong>Survey Entrants:</strong> {{ $surveyProgress->survey_entrants ?? 0 }}</div>
        <div><strong>Survey Completes:</strong> {{ $surveyProgress->survey_completes ?? 0 }}</div>
    </div>
@else
    <span class="text-muted">N/A</span>
@endif
