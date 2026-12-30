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
            function escapeQuotaModalHtml(value) {
                return String(value ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            $(document).on('click', '.toggle-quota-items', function (e) {
                e.preventDefault();
                const $btn = $(this);
                const $more = $btn.closest('.survey-quota-qualifications-cell').find('.quota-more-items').first();
                const isHidden = $more.hasClass('d-none');

                $more.toggleClass('d-none', !isHidden);
                $btn.text(isHidden ? $btn.data('less-label') : $btn.data('more-label'));
            });

            $(document).on('click', '.show-aa-quotas', function () {
                const quotaUrl = $(this).data('quota-url');
                const surveyName = $(this).data('name') || '';
                const targetContainer = $(this).data('target-container');
                const $targetSpec = $('#targetSpec');

                $('#projectName').text(surveyName);
                $targetSpec.html('<div class="text-muted">Loading quota qualifications...</div>');

                if (!quotaUrl) {
                    $targetSpec.html('<div class="text-danger">Quota endpoint is unavailable.</div>');
                    return;
                }

                $.get(quotaUrl)
                    .done(function (response) {
                        const items = Array.isArray(response && response.items) ? response.items : [];
                        if (!items.length) {
                            $targetSpec.html('<div class="text-muted">No quota qualifications returned for this survey.</div>');
                            return;
                        }

                        if (targetContainer) {
                            const lines = items.map(item => String(item.line || '').trim()).filter(Boolean);
                            if (lines.length) {
                                const quotaLimit = 3;
                                const visibleHtml = lines.slice(0, quotaLimit).map(escapeQuotaModalHtml).join('<br>');
                                const extraLines = lines.slice(quotaLimit);
                                let summaryHtml = '<div class="quota-visible-items">' + visibleHtml + '</div>';

                                if (extraLines.length) {
                                    const moreLabel = 'Show more (+' + extraLines.length + ')';
                                    summaryHtml += '<div class="quota-more-items d-none">' + extraLines.map(escapeQuotaModalHtml).join('<br>') + '</div>' +
                                        '<button type="button" class="btn btn-link btn-sm p-0 d-block toggle-quota-items" data-more-label="' + escapeQuotaModalHtml(moreLabel) + '" data-less-label="Show less">' + escapeQuotaModalHtml(moreLabel) + '</button>';
                                }

                                $(targetContainer).html(summaryHtml);
                            }
                        }

                        let rows = '';
                        items.forEach(function (item) {
                            rows += '<tr>' +
                                '<td>' + escapeQuotaModalHtml(item.question || 'Quota') + '</td>' +
                                '<td>' + escapeQuotaModalHtml(item.option || 'N/A') + '</td>' +
                                '<td>' + escapeQuotaModalHtml(item.completed_count ?? 0) + '</td>' +
                                '<td>' + escapeQuotaModalHtml(item.total_quota_count ?? 0) + '</td>' +
                                '</tr>';
                        });

                        $targetSpec.html(
                            '<div class="table-responsive">' +
                            '<table class="table table-bordered table-striped table-sm text-left mb-0">' +
                            '<thead><tr><th>Question</th><th>Option / Condition</th><th>Completed</th><th>Quota Limit</th></tr></thead>' +
                            '<tbody>' + rows + '</tbody>' +
                            '</table>' +
                            '</div>'
                        );
                    })
                    .fail(function (xhr) {
                        const msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Unable to load quota qualifications.';
                        $targetSpec.html('<div class="text-danger">' + escapeQuotaModalHtml(msg) + '</div>');
                    });
            });
        </script>
    @endpush
@endonce
