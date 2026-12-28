@php
    $quotaLimit = 3;
    $quotaLines = $survey->resolveQuotaQualificationDisplayItems()
        ->pluck('line')
        ->filter()
        ->values();
    $visibleQuotaLines = $quotaLines->take($quotaLimit);
    $extraQuotaLines = $quotaLines->slice($quotaLimit);
@endphp

<div class="survey-quota-qualifications-cell">
    <div class="aa-quota-list" id="quota-list-{{ $survey->id }}">
        @if ($quotaLines->isNotEmpty())
            <div class="quota-visible-items">
                {!! $visibleQuotaLines->map(fn ($line) => e($line))->implode('<br>') !!}
            </div>
            @if ($extraQuotaLines->isNotEmpty())
                <div class="quota-more-items d-none">
                    {!! $extraQuotaLines->map(fn ($line) => e($line))->implode('<br>') !!}
                </div>
                <button
                    type="button"
                    class="btn btn-link btn-sm p-0 d-block toggle-quota-items"
                    data-more-label="Show more (+{{ $extraQuotaLines->count() }})"
                    data-less-label="Show less"
                >Show more (+{{ $extraQuotaLines->count() }})</button>
            @endif
        @else
            <span class="text-muted">N/A</span>
        @endif
    </div>

    @if ($survey->supplier?->code == 'AA')
        <button
            type="button"
            class="btn btn-xs btn-outline-primary mt-1 show-aa-quotas"
            data-toggle="modal"
            data-target="#modalUpdate"
            data-quota-url="{{ route('api.aa-survey-quotas', ['surveyId' => $survey->project_id]) }}"
            data-target-container="#quota-list-{{ $survey->id }}"
            data-name=""
        >
            <i class="la la-refresh"></i> Quota Details
        </button>
    @endif
</div>

@once
    @push('scripts')
        <script>
            $(document).on('click', '.toggle-quota-items', function (e) {
                e.preventDefault();
                const $btn = $(this);
                const $more = $btn.closest('.survey-quota-qualifications-cell').find('.quota-more-items').first();
                const isHidden = $more.hasClass('d-none');

                $more.toggleClass('d-none', !isHidden);
                $btn.text(isHidden ? $btn.data('less-label') : $btn.data('more-label'));
            });
        </script>
    @endpush
@endonce
