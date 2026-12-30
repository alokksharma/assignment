@php
    $questionLimit = 2;
    $optionLimit = 5;
    $questions = $survey->surveyQuestionWithOptions(
        $survey->api_project_id,
        $survey->surveyQuestions->pluck('question_id')->toArray(),
       $survey->supplier?->code !== "HBG" ? $survey->language_id  : null
    )->values();
@endphp

<div class="survey-qualifications-cell">
    @forelse ($questions as $qIndex => $sq)
        @php
            $mappedOptions = $sq?->mapped_options ?? [];
            if (is_string($mappedOptions)) {
                $mappedOptions = json_decode($mappedOptions, true) ?? [];
            }

            $mappedOptions = is_array($mappedOptions) ? collect($mappedOptions) : collect();
            $mappedOptionLabels = $mappedOptions
                ->map(function ($option) {
                    if (is_array($option)) {
                        return $option['AnswerText']
                            ?? $option['option_text']
                            ?? $option['text']
                            ?? $option['label']
                            ?? $option['option']
                            ?? '';
                    }

                    return (string) $option;
                })
                ->filter(fn ($value) => is_string($value) && trim($value) !== '')
                ->values();

            $surveyOptionLabels = optional($survey->surveyQuestions?->firstWhere('question_id', $sq?->question_id))
                ->surveyOption
                ?->map(function ($opt) {
                    $text = trim((string) ($opt->option_text ?? ''));
                    $val = trim((string) ($opt->option ?? ''));
                    $option_quota = (int) ($opt->option_quota ?? 0);
                    $label = $text !== '' ? $text : $val;
                    return $label . ($option_quota > 0 ?  "(Quota: {$option_quota})" : '');
                })
                ->filter(fn ($value) => $value !== '')
                ->values() ?? collect();

            $optionLabels = $mappedOptionLabels->isNotEmpty() ? $mappedOptionLabels : $surveyOptionLabels;
            $visibleOptions = $optionLabels->take($optionLimit);
            $extraOptions = $optionLabels->slice($optionLimit);
        @endphp

        @if ($qIndex === $questionLimit)
            <div class="qual-more-items d-none">
        @endif

        <div class="qual-item mb-1">
            <strong>Q{{ $sq?->question_id }}</strong> - {{ $sq?->question }}<br>
            @if ($optionLabels->isNotEmpty())
                <span class="qual-options-wrap">
                    {{ $visibleOptions->implode(', ') }}@if ($extraOptions->isNotEmpty())<span class="qual-more-options d-none">, {{ $extraOptions->implode(', ') }}</span> <a href="javascript:void(0)" class="text-primary small toggle-qual-options" data-more-label="Show more (+{{ $extraOptions->count() }})" data-less-label="Show less">Show more (+{{ $extraOptions->count() }})</a>@endif
                </span>
            @else
                N/A
            @endif
        </div>

        @if ($qIndex >= $questionLimit && $loop->last)
            </div>
            <button
                type="button"
                class="btn btn-link btn-sm p-0 toggle-qual-items"
                data-more-label="Show more (+{{ $questions->count() - $questionLimit }})"
                data-less-label="Show less"
            >Show more (+{{ $questions->count() - $questionLimit }})</button>
        @endif
    @empty
        <span class="text-muted">N/A</span>
    @endforelse
</div>

@once
    @push('scripts')
        <script>
            $(document).on('click', '.toggle-qual-options', function (e) {
                e.preventDefault();
                const $btn = $(this);
                const $more = $btn.siblings('.qual-more-options');
                const isHidden = $more.hasClass('d-none');

                $more.toggleClass('d-none', !isHidden);
                $btn.text(isHidden ? $btn.data('less-label') : $btn.data('more-label'));
            });

            $(document).on('click', '.toggle-qual-items', function (e) {
                e.preventDefault();
                const $btn = $(this);
                const $more = $btn.closest('.survey-qualifications-cell').find('.qual-more-items').first();
                const isHidden = $more.hasClass('d-none');

                $more.toggleClass('d-none', !isHidden);
                $btn.text(isHidden ? $btn.data('less-label') : $btn.data('more-label'));
            });
        </script>
    @endpush
@endonce
