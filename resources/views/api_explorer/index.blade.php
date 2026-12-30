@extends('layouts.main')
@section('content')
<div class="content">
    <div class="container-fluid">
        <div class="d-flex justify-content-between align-items-center flex-wrap mb-3">
            <h4 class="page-title mb-0">API Result Fetcher &amp; Parameter Console</h4>
            <a href="{{ route('dashboard') }}" class="btn btn-sm btn-secondary">
                <i class="la la-arrow-left"></i> Back to Dashboard
            </a>
        </div>

        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif

        @if($errors->any())
            <div class="alert alert-danger">
                <ul class="mb-0 pl-3">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="row">
            {{-- Left Column: API Endpoint Catalog --}}
            <div class="col-md-4 mb-3">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-1">All Supplier APIs</h5>
                        <div class="btn-group btn-group-sm mt-2 w-100" role="group" id="providerFilterGroup">
                            <button type="button" class="btn btn-primary provider-filter active" data-provider="ALL">All</button>
                            <button type="button" class="btn btn-outline-primary provider-filter" data-provider="AA">Audience-Align</button>
                            <button type="button" class="btn btn-outline-primary provider-filter" data-provider="ZAM">Zamplia</button>
                            <button type="button" class="btn btn-outline-primary provider-filter" data-provider="MX">Partner</button>
                        </div>
                    </div>
                    <div class="list-group list-group-flush" id="apiEndpointList" style="max-height: 620px; overflow-y: auto;">
                        @foreach($catalog as $key => $endpoint)
                            @php
                                $requiredCount = collect($endpoint['params'])->where('required', true)->count();
                                $isActive = $key === $selectedKey;
                            @endphp
                            <a
                                href="{{ route('api.explorer', ['endpoint' => $key]) }}"
                                class="list-group-item list-group-item-action endpoint-item {{ $isActive ? 'active' : '' }}"
                                data-endpoint-key="{{ $key }}"
                                data-provider="{{ $endpoint['provider'] }}"
                            >
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="font-weight-bold">{{ $endpoint['label'] }}</span>
                                    <span class="badge {{ $endpoint['method'] === 'PUT' ? 'badge-warning' : 'badge-info' }}">
                                        {{ $endpoint['method'] }}
                                    </span>
                                </div>
                                <small class="d-block {{ $isActive ? 'text-white-50' : 'text-muted' }}">
                                    {{ $endpoint['path'] }}
                                    @if($requiredCount > 0)
                                        <span class="badge badge-danger ml-1">{{ $requiredCount }} Required</span>
                                    @else
                                        <span class="badge badge-light ml-1">No Required Params</span>
                                    @endif
                                </small>
                            </a>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- Right Column: Parameter Form & API Result Viewer --}}
            <div class="col-md-8">
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
                        <div>
                            <h5 class="card-title mb-0" id="selectedEndpointTitle">{{ $catalog[$selectedKey]['label'] }}</h5>
                            <small class="text-muted" id="selectedEndpointDesc">{{ $catalog[$selectedKey]['description'] }}</small>
                        </div>
                        <div>
                            <span class="badge badge-dark" id="selectedEndpointMethod">{{ $catalog[$selectedKey]['method'] }}</span>
                            <code id="selectedEndpointPath" class="ml-1">{{ $catalog[$selectedKey]['path'] }}</code>
                        </div>
                    </div>
                    <div class="card-body">
                        <form id="apiExplorerForm" method="POST" action="{{ route('api.explorer.fetch') }}">
                            @csrf
                            <input type="hidden" name="endpoint_key" id="endpointKeyInput" value="{{ $selectedKey }}">

                            <div class="form-row">
                                <div class="form-group col-md-6">
                                    <label for="supplierIdSelect" class="font-weight-bold">Supplier Project</label>
                                    <select name="supplier_id" id="supplierIdSelect" class="form-control">
                                        <option value="">Auto-detect by Provider</option>
                                        @foreach($suppliers as $supplier)
                                            <option value="{{ $supplier->id }}" data-code="{{ $supplier->code }}">
                                                {{ $supplier->name }} ({{ $supplier->code }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-6">
                                    <label for="previewPerPage" class="font-weight-bold">Result Rows Per Page</label>
                                    <select id="previewPerPage" class="form-control">
                                        <option value="10">10 rows</option>
                                        <option value="25" selected>25 rows</option>
                                        <option value="50">50 rows</option>
                                        <option value="100">100 rows</option>
                                    </select>
                                </div>
                            </div>

                            <div id="dynamicParamsContainer" class="row"></div>

                            <div class="d-flex flex-wrap align-items-center mt-2">
                                <button type="submit" id="fetchApiBtn" class="btn btn-primary mr-2 mb-2">
                                    <i class="la la-cloud-download"></i> Fetch API Result
                                </button>
                                <a href="#" id="runSyncRouteBtn" class="btn btn-success mr-2 mb-2 d-none" target="_blank" rel="noopener">
                                    <i class="la la-refresh"></i> Open Sync Page (Save to DB)
                                </a>
                                <button type="button" id="resetParamsBtn" class="btn btn-light mb-2">
                                    Reset Parameters
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                {{-- Result Card --}}
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
                        <h5 class="card-title mb-0">API Response Output</h5>
                        <div class="d-flex align-items-center flex-wrap" id="resultMetaBadges">
                            @if($fetchResult && ! empty($fetchResult['status']))
                                <span class="badge badge-success mr-1">HTTP {{ $fetchResult['http_status'] }}</span>
                                <span class="badge badge-info mr-1">{{ $fetchResult['total_records'] }} Record(s)</span>
                                <span class="badge badge-secondary mr-1">{{ $fetchResult['duration_ms'] }} ms</span>
                            @endif
                        </div>
                    </div>
                    <div class="card-body">
                        <div id="apiAlertBox" class="{{ ($fetchResult && empty($fetchResult['status'])) ? 'alert alert-danger' : 'd-none' }}">
                            {{ ($fetchResult && empty($fetchResult['status'])) ? ($fetchResult['message'] ?? 'Request failed.') : '' }}
                        </div>

                        <div id="apiLoadingBox" class="text-center py-4 d-none">
                            <div class="spinner-border text-primary" role="status"></div>
                            <div class="mt-2 text-muted">Fetching API response...</div>
                        </div>

                        <div id="apiResultContainer" class="{{ ($fetchResult && ! empty($fetchResult['status'])) ? '' : 'd-none' }}">
                            <div class="mb-2 small text-muted text-break" id="resultUrlLine"></div>

                            <ul class="nav nav-tabs mb-3" role="tablist">
                                <li class="nav-item">
                                    <a class="nav-link active" data-toggle="tab" href="#tabTableView" role="tab">Table View</a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link" data-toggle="tab" href="#tabJsonView" role="tab">Raw JSON</a>
                                </li>
                            </ul>

                            <div class="tab-content">
                                <div class="tab-pane fade show active" id="tabTableView" role="tabpanel">
                                    <div class="table-responsive" id="resultTableWrap"></div>
                                    <div class="d-flex justify-content-between align-items-center mt-3" id="resultPaginationWrap"></div>
                                </div>
                                <div class="tab-pane fade" id="tabJsonView" role="tabpanel">
                                    <div class="mb-2 text-right">
                                        <button type="button" class="btn btn-xs btn-outline-secondary" id="copyJsonBtn">
                                            <i class="la la-copy"></i> Copy JSON
                                        </button>
                                    </div>
                                    <pre id="rawJsonOutput" class="bg-light p-3 border rounded small" style="max-height: 520px; overflow: auto;"></pre>
                                </div>
                            </div>
                        </div>

                        <div id="apiEmptyPlaceholder" class="text-muted text-center py-4 {{ $fetchResult ? 'd-none' : '' }}">
                            Select any API endpoint on the left, enter required parameters if highlighted, and click <strong>Fetch API Result</strong>.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const catalog = @json($catalog);
    const lookupOptions = {
        aa_country: @json($aaCountries),
        aa_language: @json($aaLanguages),
        aa_survey: @json($aaSurveys),
        zam_language: @json($zamLanguages),
        zam_survey: @json($zamSurveys),
    };
    const syncRouteTemplates = {
        'api.aa-country-sync': @json(route('api.aa-country-sync')),
        'api.aa-lang-sync': @json(route('api.aa-lang-sync')),
        'api.aa-qualification-sync': @json(route('api.aa-qualification-sync')),
        'api.aa-survey-sync': @json(route('api.aa-survey-sync')),
        'api.aa-survey-qualifications': @json(url('/aa-survey-qualifications/__PARAM__')),
        'api.aa-survey-quotas': @json(url('/aa-survey-quotas/__PARAM__')),
        'api.aa-survey-progress': @json(url('/aa-survey-progress/__PARAM__')),
        'api.lang-sync': @json(route('api.lang-sync')),
        'api.zamp-demographics': @json(route('api.zamp-demographics')),
        'api.servey': @json(route('api.servey')),
        'api.zamp-quota': @json(url('/zamp-quota/__PARAM__')),
        'languages.sync': @json(\Illuminate\Support\Facades\Route::has('languages.sync') ? route('languages.sync') : ''),
        'countries.sync': @json(\Illuminate\Support\Facades\Route::has('countries.sync') ? route('countries.sync') : ''),
        'questions.sync': @json(\Illuminate\Support\Facades\Route::has('questions.sync') ? route('questions.sync') : ''),
        'surveys.sync': @json(\Illuminate\Support\Facades\Route::has('surveys.sync') ? route('surveys.sync') : ''),
    };

    let currentKey = @json($selectedKey);
    let currentRecords = [];
    let currentColumns = [];
    let currentPage = 1;

    function esc(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function autoSelectSupplier(provider) {
        const $select = $('#supplierIdSelect');
        if (provider === 'AA' || provider === 'ZAM') {
            const match = $select.find('option').filter(function () {
                return $(this).data('code') === provider;
            }).first();
            $select.val(match.length ? match.val() : '');
        } else {
            const match = $select.find('option').filter(function () {
                const code = $(this).data('code');
                return code && code !== 'AA' && code !== 'ZAM';
            }).first();
            $select.val(match.length ? match.val() : '');
        }
    }

    function renderParamsForm(endpointKey, presetValues) {
        const meta = catalog[endpointKey];
        if (!meta) return;

        currentKey = endpointKey;
        $('#endpointKeyInput').val(endpointKey);
        $('#selectedEndpointTitle').text(meta.label);
        $('#selectedEndpointDesc').text(meta.description || '');
        $('#selectedEndpointMethod').text(meta.method);
        $('#selectedEndpointPath').text(meta.path);

        autoSelectSupplier(meta.provider);

        const $container = $('#dynamicParamsContainer');
        $container.empty();

        if (!meta.params || !meta.params.length) {
            $container.html('<div class="col-12 mb-2"><div class="alert alert-light border mb-0 small text-muted">No extra parameters required for this endpoint. Click <strong>Fetch API Result</strong> directly.</div></div>');
            updateSyncRouteButton();
            return;
        }

        meta.params.forEach(function (param) {
            const preset = (presetValues && presetValues[param.name] !== undefined) ? presetValues[param.name] : '';
            const reqBadge = param.required
                ? '<span class="text-danger font-weight-bold ml-1">* Required</span>'
                : '<span class="text-muted small ml-1">(Optional)</span>';

            if (param.type === 'checkbox') {
                const checkedAttr = preset ? 'checked' : '';
                $container.append(
                    '<div class="form-group col-md-6 d-flex align-items-center mt-2">' +
                        '<div class="form-check mb-0">' +
                            '<label class="form-check-label">' +
                                '<input type="checkbox" class="form-check-input explorer-param-input" name="params[' + esc(param.name) + ']" value="1" ' + checkedAttr + '>' +
                                '<span class="form-check-sign">' + esc(param.label) + '</span>' +
                            '</label>' +
                        '</div>' +
                    '</div>'
                );
                return;
            }

            if (lookupOptions[param.type] && lookupOptions[param.type].length) {
                let optionsHtml = '<option value="">-- Select or type custom below --</option>';
                lookupOptions[param.type].forEach(function (opt) {
                    const selected = (String(preset) === String(opt.value)) ? 'selected' : '';
                    optionsHtml += '<option value="' + esc(opt.value) + '" ' + selected + '>' + esc(opt.label) + '</option>';
                });

                $container.append(
                    '<div class="form-group col-md-6">' +
                        '<label class="font-weight-bold">' + esc(param.label) + reqBadge + '</label>' +
                        '<select class="form-control mb-1 lookup-select" data-target-input="param-input-' + esc(param.name) + '">' + optionsHtml + '</select>' +
                        '<input type="text" id="param-input-' + esc(param.name) + '" name="params[' + esc(param.name) + ']" class="form-control explorer-param-input" value="' + esc(preset) + '" placeholder="' + esc(param.placeholder || '') + '" ' + (param.required ? 'required' : '') + '>' +
                    '</div>'
                );
                return;
            }

            $container.append(
                '<div class="form-group col-md-6">' +
                    '<label class="font-weight-bold">' + esc(param.label) + reqBadge + '</label>' +
                    '<input type="text" name="params[' + esc(param.name) + ']" class="form-control explorer-param-input" value="' + esc(preset) + '" placeholder="' + esc(param.placeholder || '') + '" ' + (param.required ? 'required' : '') + '>' +
                '</div>'
            );
        });

        updateSyncRouteButton();
    }

    function collectParamValues() {
        const values = {};
        $('#apiExplorerForm').find('.explorer-param-input').each(function () {
            const match = String($(this).attr('name') || '').match(/^params\[(.+)\]$/);
            if (!match) return;
            const key = match[1];
            if ($(this).attr('type') === 'checkbox') {
                if ($(this).is(':checked')) values[key] = '1';
            } else {
                const v = String($(this).val() || '').trim();
                if (v !== '') values[key] = v;
            }
        });
        return values;
    }

    function updateSyncRouteButton() {
        const meta = catalog[currentKey];
        const $btn = $('#runSyncRouteBtn');

        if (!meta || !meta.sync_route || !syncRouteTemplates[meta.sync_route]) {
            $btn.addClass('d-none').attr('href', '#');
            return;
        }

        let url = syncRouteTemplates[meta.sync_route];
        const params = collectParamValues();

        if (meta.sync_route_param) {
            const pathVal = params[meta.sync_route_param];
            if (!pathVal) {
                $btn.addClass('d-none').attr('href', '#');
                return;
            }
            url = url.replace('__PARAM__', encodeURIComponent(pathVal));
        }

        const qs = new URLSearchParams();
        const supplierId = $('#supplierIdSelect').val();
        if (supplierId) qs.set('supplier_id', supplierId);

        Object.keys(params).forEach(function (k) {
            if (k !== meta.sync_route_param) {
                qs.set(k, params[k]);
            }
        });

        const queryStr = qs.toString();
        if (queryStr) {
            url += (url.includes('?') ? '&' : '?') + queryStr;
        }

        $btn.removeClass('d-none').attr('href', url);
    }

    function formatCell(val) {
        if (val === null || val === undefined || val === '') {
            return '<span class="text-muted">null</span>';
        }
        if (typeof val === 'boolean') {
            return val ? '<span class="badge badge-success">true</span>' : '<span class="badge badge-secondary">false</span>';
        }
        if (typeof val === 'object') {
            const json = JSON.stringify(val);
            const short = json.length > 90 ? json.slice(0, 90) + '...' : json;
            return '<code class="small" title="' + esc(json) + '">' + esc(short) + '</code>';
        }
        const s = String(val);
        if (/^https?:\/\//i.test(s)) {
            return '<span class="small text-break" style="word-break:break-all;">' + esc(s) + '</span>';
        }
        return esc(s);
    }

    function renderTablePage() {
        const $wrap = $('#resultTableWrap');
        const $pager = $('#resultPaginationWrap');

        if (!currentRecords.length || !currentColumns.length) {
            $wrap.html('<div class="alert alert-light border text-muted mb-0">No tabular rows detected in this response. Switch to <strong>Raw JSON</strong> to inspect the payload.</div>');
            $pager.empty();
            return;
        }

        const pageSize = Math.max(1, parseInt($('#previewPerPage').val() || '25', 10));
        const totalRows = currentRecords.length;
        const totalPages = Math.max(1, Math.ceil(totalRows / pageSize));
        if (currentPage > totalPages) currentPage = totalPages;

        const start = (currentPage - 1) * pageSize;
        const pageRows = currentRecords.slice(start, start + pageSize);

        let thead = '<tr><th>#</th>';
        currentColumns.forEach(function (col) {
            thead += '<th class="text-nowrap">' + esc(col) + '</th>';
        });
        thead += '</tr>';

        let tbody = '';
        pageRows.forEach(function (row, idx) {
            tbody += '<tr><td class="text-muted">' + (start + idx + 1) + '</td>';
            currentColumns.forEach(function (col) {
                tbody += '<td>' + formatCell(row ? row[col] : null) + '</td>';
            });
            tbody += '</tr>';
        });

        $wrap.html(
            '<table class="table table-bordered table-striped table-sm mb-0">' +
                '<thead class="thead-light">' + thead + '</thead>' +
                '<tbody>' + tbody + '</tbody>' +
            '</table>'
        );

        if (totalPages > 1) {
            $pager.html(
                '<button type="button" class="btn btn-sm btn-outline-secondary result-prev-btn" ' + (currentPage === 1 ? 'disabled' : '') + '>Previous</button>' +
                '<span class="small text-muted">Showing ' + (start + 1) + '–' + (start + pageRows.length) + ' of ' + totalRows + ' (Page ' + currentPage + ' / ' + totalPages + ')</span>' +
                '<button type="button" class="btn btn-sm btn-outline-secondary result-next-btn" ' + (currentPage === totalPages ? 'disabled' : '') + '>Next</button>'
            );
        } else {
            $pager.html('<span class="small text-muted">Showing all ' + totalRows + ' record(s)</span>');
        }
    }

    function renderFetchResult(res) {
        $('#apiEmptyPlaceholder').addClass('d-none');

        if (!res || !res.status) {
            $('#apiResultContainer').addClass('d-none');
            $('#resultMetaBadges').empty();
            $('#apiAlertBox').removeClass('d-none alert-success').addClass('alert alert-danger').text((res && res.message) ? res.message : 'Unable to fetch API result.');
            return;
        }

        $('#apiAlertBox').addClass('d-none').text('');
        $('#apiResultContainer').removeClass('d-none');

        const badges =
            '<span class="badge badge-success mr-1">HTTP ' + esc(res.http_status) + '</span>' +
            '<span class="badge badge-info mr-1">' + esc(res.total_records) + ' Record(s)</span>' +
            '<span class="badge badge-secondary mr-1">' + esc(res.duration_ms) + ' ms</span>' +
            (res.cached ? '<span class="badge badge-warning">Cached</span>' : '<span class="badge badge-primary">Live</span>');

        $('#resultMetaBadges').html(badges);
        $('#resultUrlLine').html('<strong>' + esc(res.method) + '</strong> ' + esc(res.target_url));

        currentRecords = Array.isArray(res.records) ? res.records : [];
        currentColumns = Array.isArray(res.columns) ? res.columns : [];
        currentPage = 1;
        renderTablePage();

        $('#rawJsonOutput').text(JSON.stringify(res.payload, null, 2));
    }

    $(document).on('click', '.provider-filter', function () {
        const provider = $(this).data('provider');
        $('.provider-filter').removeClass('active btn-primary').addClass('btn-outline-primary');
        $(this).addClass('active btn-primary').removeClass('btn-outline-primary');

        $('.endpoint-item').each(function () {
            const matches = provider === 'ALL' || $(this).data('provider') === provider;
            $(this).toggleClass('d-none', !matches);
        });
    });

    $(document).on('click', '.endpoint-item', function (e) {
        e.preventDefault();
        const key = $(this).data('endpoint-key');
        $('.endpoint-item').removeClass('active');
        $('.endpoint-item small').removeClass('text-white-50').addClass('text-muted');
        $(this).addClass('active');
        $(this).find('small').removeClass('text-muted').addClass('text-white-50');
        renderParamsForm(key, {});
    });

    $(document).on('change', '.lookup-select', function () {
        const targetId = $(this).data('target-input');
        const val = $(this).val();
        if (val !== '') {
            $('#' + targetId).val(val).trigger('input');
        }
    });

    $(document).on('input change', '.explorer-param-input, #supplierIdSelect', function () {
        updateSyncRouteButton();
    });

    $(document).on('click', '#resetParamsBtn', function () {
        renderParamsForm(currentKey, {});
    });

    $(document).on('change', '#previewPerPage', function () {
        currentPage = 1;
        renderTablePage();
    });

    $(document).on('click', '.result-prev-btn', function () {
        if (currentPage > 1) { currentPage--; renderTablePage(); }
    });

    $(document).on('click', '.result-next-btn', function () {
        const pageSize = Math.max(1, parseInt($('#previewPerPage').val() || '25', 10));
        const totalPages = Math.max(1, Math.ceil(currentRecords.length / pageSize));
        if (currentPage < totalPages) { currentPage++; renderTablePage(); }
    });

    $(document).on('click', '#copyJsonBtn', function () {
        const text = $('#rawJsonOutput').text();
        if (navigator.clipboard && text) {
            navigator.clipboard.writeText(text);
        }
    });

    $('#apiExplorerForm').on('submit', function (e) {
        e.preventDefault();
        $('#apiAlertBox').addClass('d-none');
        $('#apiEmptyPlaceholder').addClass('d-none');
        $('#apiResultContainer').addClass('d-none');
        $('#apiLoadingBox').removeClass('d-none');
        $('#fetchApiBtn').prop('disabled', true);

        $.ajax({
            url: $(this).attr('action'),
            method: 'POST',
            data: $(this).serialize(),
            headers: { 'Accept': 'application/json' }
        })
        .done(function (res) {
            renderFetchResult(res);
        })
        .fail(function (xhr) {
            const res = xhr.responseJSON || { status: false, message: xhr.statusText || 'Request failed.' };
            renderFetchResult(res);
        })
        .always(function () {
            $('#apiLoadingBox').addClass('d-none');
            $('#fetchApiBtn').prop('disabled', false);
        });
    });

    const initialResult = @json($fetchResult);
    renderParamsForm(currentKey, (initialResult && initialResult.params) ? initialResult.params : {});
    if (initialResult && initialResult.status) {
        renderFetchResult(initialResult);
    }
})();
</script>
@endpush
