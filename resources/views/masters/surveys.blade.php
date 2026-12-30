@extends('layouts.main')
@section('content')
<div class="content">
    <div class="container-fluid">
        <h4 class="page-title">Survey List </h4>
        <div class="row">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">
                        <div class="d-flex justify-content-between align-items-center flex-wrap">
                            <h5 class="mb-0">Client Survey List</h5>
                            <form id="searchForm"  action="{{ route('surveys') }}" method="GET" class="form-inline">
                                <div class="form-group mr-2">
                                     <label for="search" class="pr-3 font-weight-bold">Search</label>
                                    <input type="text" name="q" class="form-control me-2" placeholder="Search survey..." value="{{ request('q') }}">
                                </div>
                                 <div class="form-group mr-2">
                                    <label for="vpi" class="pr-3 font-weight-bold">Project Status</label>
                                    <select name="survey_status" id="vpi" class="form-control vendor_list select2">
                                        <option value="" {{ blank(request('survey_status')) ? 'selected' : '' }}>All</option>
                                        <option value="Live" {{ request('survey_status') == 'Live' ? 'selected' : '' }}>Live</option>
                                        <option value="Pause" {{ request('survey_status') == 'Pause' ? 'selected' : '' }}>Pause</option>
                                        <option value="Test" {{ request('survey_status') == 'Test' ? 'selected' : '' }}>Test</option>
                                    </select>
                                </div>
                                <div class="form-group mr-2">
                                    <label for="supplier_id" class="pr-3 font-weight-bold">Supplier</label>
                                    <select name="supplier_id" id="supplier_id" class="form-control vendor_list select2">
                                        <option value="">All Suppliers</option>
                                        @foreach($suppliers as $supplier)
                                            <option value="{{ $supplier->id }}"
                                                {{ request('supplier_id') == $supplier->id ? 'selected' : '' }}>
                                                {{ $supplier->name }} - {{ $supplier->code }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="btn btn-light btn-sm mr-2">
                                    <i class="fa fa-search">Filter</i>
                                </button>
                                @if(request('q'))
                                    <a href="{{ route('surveys') }}" class="btn btn-secondary ms-2">
                                        Reset
                                    </a>
                                @endif

                            </form>
                        </div>
                        @if(session('success'))
                            <div class="alert alert-success mt-3 mb-0">
                                {{ session('success') }}
                            </div>
                        @endif

                        @if(session('error'))
                            <div class="alert alert-danger mt-3 mb-0">
                                {{ session('error') }}
                            </div>
                        @endif
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Project Id</th>
                                    <th>Project name</th>
                                    <th>Project Code</th>
                                    <th>Country</th>
                                    <th>Language</th>
                                    <th>Category</th>
                                    <th>Currency</th>
                                    <th>Audience Type</th>
                                    <th>Pii Collection</th>
                                    <th>Application Download</th>
                                    <th>Facial Coding</th>
                                    <th>Project Ir</th>
                                    <th>Project loi</th>
                                    <th>CPI</th>
                                    <th>Quota</th>
                                    <th>Live Click Quota</th>
                                    <th>Test Click Quota</th>
                                    <th>Project Start Date</th>
                                    <th>Project End Date</th>
                                    <th>Live Url</th>
                                    <th>Test Url</th>
                                    <th>Status</th>
                                    <th>Device Type</th>
                                    <th>Qualification</th>
                                    <th>Target Specs</th>
                                    <th> Demographics/Qualification Set</th>
                                    <th>Quota Qualifications/Details</th>
                                    <th>Client Survey Progress</th>


                                </tr>
                            </thead>
                            <tbody>
                                @php
                                    $i = 0;
                                @endphp
                                @forelse($surveys as $survey)
                                    @php
                                    $i++;
                                    @endphp
                                <tr>
                                    <th scope="row">{{ $i }}</th>
                                    <td>{{ ($survey->supplier?->code ?? 'mx').''.$survey->project_id }}</td>
                                    <td>{{ $survey->project_name }}</td>
                                    <td>{{ $survey->project_code }}</td>
                                    <td>{{ $survey->country?->name }}</td>
                                    <td>{{ $survey->language?->name }}</td>
                                    <td>{{ $survey->category }}</td>
                                    <td>{{ $survey->currency }}</td>
                                    <td>{{ $survey->audience_type }}</td>
                                    <td>{{ $survey->pii_collection }}</td>
                                    <td>{{ $survey->application_download ?? 'No' }}</td>
                                    <td>{{ $survey->facial_coding ?? 'No' }}</td>
                                    <td>{{ $survey->project_ir }}</td>
                                    <td>{{ $survey->project_loi }}</td>
                                    <td>${{ $survey->cpi }}</td>
                                    <td>{{ $survey->quota }}</td>
                                    <td>{{ $survey->live_click_quota }}</td>
                                    <td>{{ $survey->test_click_quota }}</td>
                                    <td>{{ $survey->project_start_date }}</td>
                                    <td>{{ $survey->project_end_date }}</td>
                                    <td>@if ($survey->live_url)
                                        {{ $survey->live_url }}
                                        @elseif ($survey->supplier?->code == "ZAM")
                                            <a href="{{ route('api.zamp-link',['survey' => $survey->id, 'SurveyId' => $survey->project_id]) }}" class="btn btn-sm btn-primary">
                                                Generate link
                                            </a>
                                        @endif
                                    </td>
                                    <td>{{ $survey->test_url }}</td>
                                    <td>{{ $survey->status }}</td>
                                    <td>{{ !empty($survey->device_type) ? $survey->device_type : 'all' }}</td>
                                    <td>
                                        @include('masters.partials.survey_qualifications_cell', ['survey' => $survey])
                                    </td>

                                    {{-- <td>{!! $survey->target_spec !!}</td> --}}
                                    <th>
                                        @if ($survey->target_spec)
                                                  <button
                                                type="button"
                                                class="btn btn-sm btn-primary show-details"
                                                data-toggle="modal"
                                                data-target="#modalUpdate"
                                                data-id="{{ $survey->id }}"
                                                data-target-spec="{{ $survey->target_spec }}"
                                                data-name=""
                                            >
                                                <p><i class="la la-hand-pointer-o"></i> Show details</p>
                                            </button>
                                        @else
                                            <span class="text-muted">N/A</span>

                                        @endif
                                    </th>
                                     <th>
                                       @if ($survey->supplier?->code == "ZAM")
                                            <button type="button" class="btn btn-sm btn-primary show-details"
                                                data-toggle="modal" data-target="#modalUpdate"
                                                data-demo-url="{{ route('surveys.demographics', $survey) }}"
                                                data-name="{{ $survey->project_name }}">
                                                <p><i class="la la-hand-pointer-o"></i> Demographics</p>
                                            </button>
                                        @else
                                            <span class="text-muted">N/A</span>
                                        @endif
                                    </th>
                                     <td>
                                        @include('masters.partials.survey_quota_qualifications_cell', ['survey' => $survey])
                                    </td>
                                    <td>
                                        @php
                                            $surveyProgress = $survey->progress;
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
                                        @include('masters.partials.survey_progress_cell', ['survey' => $survey])
                                    </td>
                                </tr>
                                @empty
                                    <tr>
                                        <td colspan="29" class="text-center">No records found.</td>
                                    </tr>
                                @endforelse
                                    {{-- pagination --}}
                                    @if ($surveys->hasPages())
                                            <tr>
                                        <td colspan="29" class="text-left">
                                            <div class="d-flex justify-content-left">
                                                {{ $surveys->appends(request()->query())->links('pagination::bootstrap-4') }}
                                            </div>
                                        </td>
                                    </tr>
                                    @endif
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
@push('scripts')
    <script>
        $(document).on('click', '.show-details', function () {
            let targetSpec = $(this).data('target-spec') || '';
            let $targetSpec = $('#targetSpec');

            if (!targetSpec) {
                $targetSpec.html('<div class="text-muted">No details available.</div>');
                return;
            }

            const pageSize = 10;
            const $temp = $('<div>').html(String(targetSpec));
            const $table = $temp.find('table').first();

            if ($table.length) {
                const $rows = $table.find('tbody tr');
                const totalRows = $rows.length;
                const totalPages = Math.max(1, Math.ceil(totalRows / pageSize));
                let currentPage = 1;

                function renderPage() {
                    const start = (currentPage - 1) * pageSize;
                    const end = start + pageSize;
                    const $pageRows = $rows.slice(start, end).clone();

                    const $clone = $table.clone();
                    $clone.find('tbody').empty().append($pageRows);

                    const $pager = $(
                        '<div class="d-flex justify-content-between align-items-center mt-3">' +
                        '<button type="button" class="btn btn-sm btn-outline-secondary prev-page" ' + (currentPage === 1 ? 'disabled' : '') + '>Previous</button>' +
                        '<span class="text-muted small">Page <strong>' + currentPage + '</strong> of ' + totalPages + '</span>' +
                        '<button type="button" class="btn btn-sm btn-outline-secondary next-page" ' + (currentPage === totalPages ? 'disabled' : '') + '>Next</button>' +
                        '</div>'
                    );

                    $targetSpec.html($clone.prop('outerHTML') + $pager.prop('outerHTML'));

                    $targetSpec.find('.prev-page').off('click').on('click', function () {
                        if (currentPage > 1) {
                            currentPage -= 1;
                            renderPage();
                        }
                    });

                    $targetSpec.find('.next-page').off('click').on('click', function () {
                        if (currentPage < totalPages) {
                            currentPage += 1;
                            renderPage();
                        }
                    });
                }

                if (totalRows === 0) {
                    $targetSpec.html('<div class="text-muted">No details available.</div>');
                    return;
                }

                renderPage();
                return;
            }

            $targetSpec.html('<div class="table-responsive">' + targetSpec + '</div>');


        });
    </script>
    <script>
        let demoUrl = null;

        function loadDemographics(page) {
            $('#targetSpec').html('<div class="text-muted">Loading...</div>');
            $.get(demoUrl, { page: page })
                .done(html => $('#targetSpec').html(html))
                .fail(() => $('#targetSpec').html('<div class="text-danger">Unable to load demographics.</div>'));
        }

        $(document).on('click', '.demo-page:not([disabled])', function () {
            loadDemographics($(this).data('page'));
        });

        $(document).on('click', '.show-details', function () {
            // Demographics button: load page 1 from the server
            if ($(this).data('demo-url')) {
                demoUrl = $(this).data('demo-url');
                loadDemographics(1);
                return;
            }

            // Existing target_spec behaviour (client-side paging)
            let targetSpec = $(this).data('target-spec') || '';
            let $targetSpec = $('#targetSpec');

            if (!targetSpec) {
                $targetSpec.html('<div class="text-muted">No details available.</div>');
                return;
            }

            const pageSize = 10;
            const $temp = $('<div>').html(String(targetSpec));
            const $table = $temp.find('table').first();

            if ($table.length) {
                const $rows = $table.find('tbody tr');
                const totalRows = $rows.length;
                const totalPages = Math.max(1, Math.ceil(totalRows / pageSize));
                let currentPage = 1;

                function renderPage() {
                    const start = (currentPage - 1) * pageSize;
                    const $pageRows = $rows.slice(start, start + pageSize).clone();
                    const $clone = $table.clone();
                    $clone.find('tbody').empty().append($pageRows);

                    const pager =
                        '<div class="d-flex justify-content-between align-items-center mt-3">' +
                        '<button type="button" class="btn btn-sm btn-outline-secondary prev-page" ' + (currentPage === 1 ? 'disabled' : '') + '>Previous</button>' +
                        '<span class="text-muted small">Page <strong>' + currentPage + '</strong> of ' + totalPages + '</span>' +
                        '<button type="button" class="btn btn-sm btn-outline-secondary next-page" ' + (currentPage === totalPages ? 'disabled' : '') + '>Next</button>' +
                        '</div>';

                    $targetSpec.html($clone.prop('outerHTML') + pager);

                    $targetSpec.find('.prev-page').off('click').on('click', function () {
                        if (currentPage > 1) { currentPage--; renderPage(); }
                    });
                    $targetSpec.find('.next-page').off('click').on('click', function () {
                        if (currentPage < totalPages) { currentPage++; renderPage(); }
                    });
                }

                if (totalRows === 0) {
                    $targetSpec.html('<div class="text-muted">No details available.</div>');
                    return;
                }
                renderPage();
                return;
            }

            $targetSpec.html('<div class="table-responsive">' + targetSpec + '</div>');
        });

        function escapeQuotaHtml(value) {
            return String(value ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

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
                            const visibleHtml = lines.slice(0, quotaLimit).map(escapeQuotaHtml).join('<br>');
                            const extraLines = lines.slice(quotaLimit);
                            let summaryHtml = '<div class="quota-visible-items">' + visibleHtml + '</div>';

                            if (extraLines.length) {
                                const moreLabel = 'Show more (+' + extraLines.length + ')';
                                summaryHtml += '<div class="quota-more-items d-none">' + extraLines.map(escapeQuotaHtml).join('<br>') + '</div>' +
                                    '<button type="button" class="btn btn-link btn-sm p-0 d-block toggle-quota-items" data-more-label="' + escapeQuotaHtml(moreLabel) + '" data-less-label="Show less">' + escapeQuotaHtml(moreLabel) + '</button>';
                            }

                            $(targetContainer).html(summaryHtml);
                        }
                    }

                    let rows = '';
                    items.forEach(function (item) {
                        rows += '<tr>' +
                            '<td>' + escapeQuotaHtml(item.question || 'Quota') + '</td>' +
                            '<td>' + escapeQuotaHtml(item.option || 'N/A') + '</td>' +
                            '<td>' + escapeQuotaHtml(item.completed_count ?? 0) + '</td>' +
                            '<td>' + escapeQuotaHtml(item.total_quota_count ?? 0) + '</td>' +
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
                    $targetSpec.html('<div class="text-danger">' + escapeQuotaHtml(msg) + '</div>');
                });
        });
    </script>
@endpush


