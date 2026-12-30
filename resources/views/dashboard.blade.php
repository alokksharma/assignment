@extends('layouts.main')
@section('content')

<div class="content">
    <div class="container-fluid">
        <h4 class="page-title">Dashboard </h4>
        <div class="row">
            @if (auth()->user()->hasRole('Admin') || auth()->user()->hasRole('SuperAdmin'))
            <div class="col-md-3">
                <div class="card card-stats card-warning">
                    <div class="card-body ">
                        <div class="row">
                            <div class="col-5">
                                <div class="icon-big text-center">
                                    <i class="la la-bar-chart"></i>
                                </div>
                            </div>
                            <div class="col-7 d-flex align-items-center">
                                <div class="numbers">
                                    <p class="card-category">All Surveys</p>
                                    <h4 class="card-title">{{$surveysCount['total']}}</h4>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card card-stats card-success">
                    <div class="card-body ">
                        <div class="row">
                            <div class="col-5">
                                <div class="icon-big text-center">
                                    <i class="la la-map"></i>
                                </div>
                            </div>
                            <div class="col-7 d-flex align-items-center">
                                <div class="numbers">
                                    <p class="card-category">Total Countries</p>
                                    <h4 class="card-title">{{$countriesCount}}</h4>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card card-stats card-primary">
                    <div class="card-body ">
                        <div class="row">
                            <div class="col-5">
                                <div class="icon-big text-center">
                                    <i class="la la-language"></i>
                                </div>
                            </div>
                            <div class="col-7 d-flex align-items-center">
                                <div class="numbers">
                                    <p class="card-category">All Languages</p>
                                    <h4 class="card-title">{{$languagesCount}}</h4>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card card-stats card-danger">
                    <div class="card-body ">
                        <div class="row">
                            <div class="col-5">
                                <div class="icon-big text-center">
                                    <i class="la la-question"></i>
                                </div>
                            </div>
                            <div class="col-7 d-flex align-items-center">
                                <div class="numbers">
                                    <p class="card-category">All Questions</p>
                                    <h4 class="card-title">{{$questionsCount}}</h4>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            @elseif (auth()->user()->hasRole('Vendor'))
                <div class="col-md-3">
                    <div class="card card-stats card-warning">
                        <div class="card-body ">
                            <div class="row">
                                <div class="col-5">
                                    <div class="icon-big text-center">
                                        <i class="la la-adjust"></i>
                                    </div>
                                </div>
                                <div class="col-7 d-flex align-items-center">
                                    <div class="numbers">
                                        <p class="card-category">All Project Assigned</p>
                                        <h4 class="card-title">{{$totalAssignProject}}</h4>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            @endif
        </div>
        @if (auth()->user()->hasRole('Admin') || auth()->user()->hasRole('SuperAdmin'))
        <div class="card mb-3">
            <div class="card-header">
                <ul class="nav nav-tabs card-header-tabs" id="dashboardSyncTabs" role="tablist">
                    <li class="nav-item">
                        <a class="nav-link active" id="zamp-tab" data-toggle="tab" href="#tab-zamp" role="tab" aria-controls="tab-zamp" aria-selected="true">
                            Zamp
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" id="aa-feed-tab" data-toggle="tab" href="#tab-aa-feed" role="tab" aria-controls="tab-aa-feed" aria-selected="false">
                            AA Feed
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" id="mx-hbg-tab" data-toggle="tab" href="#tab-mx-hbg" role="tab" aria-controls="tab-mx-hbg" aria-selected="false">
                            MX &amp; HBG
                        </a>
                    </li>
                </ul>
            </div>
            <div class="card-body">
                <div class="tab-content" id="dashboardSyncTabsContent">
                    <div class="tab-pane fade show active" id="tab-zamp" role="tabpanel" aria-labelledby="zamp-tab">
                        <div class="row row-card-no-pd">
                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync Languages</p>
                                        <a href="{{ route('api.lang-sync') }}" class="btn btn-warning btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-language"></i> Sync Languages
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync Qualification</p>
                                        <a href="{{ route('api.zamp-qualification') }}" class="btn btn-success btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-check-circle"></i> Sync Qualification
                                        </a>
                                    </div>
                                </div>
                            </div>

                            @if ($hasZampLanguages ?? false)
                                <div class="col-md-3">
                                    <div class="card mb-0">
                                        <div class="card-body">
                                            <p class="fw-bold mt-1">Sync Survey Projects</p>
                                            <a href="{{ route('api.servey') }}" class="btn btn-info btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                                <i class="la la-list-alt"></i> Sync Surveys
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card mb-0">
                                        <div class="card-body">
                                            <p class="fw-bold mt-1">Sync Demographics</p>
                                            <a href="{{ route('api.zamp-demographics') }}" class="btn btn-primary btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                                <i class="la la-list-alt"></i> Sync Demographics
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="tab-pane fade" id="tab-aa-feed" role="tabpanel" aria-labelledby="aa-feed-tab">
                        {{-- <div class="row row-card-no-pd mb-3">
                            <div class="col-md-3">
                                <div class="card">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync AA Countries</p>
                                        <a href="{{ route('api.aa-country-sync') }}" class="btn btn-primary btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-map"></i> Sync AA Countries
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="card">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync AA Languages</p>
                                        <a href="{{ route('api.aa-lang-sync') }}" class="btn btn-warning btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-language"></i> Sync AA Languages
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="card">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Fetch All API Results</p>
                                        <a href="{{ route('api.explorer') }}" class="btn btn-success btn-full text-left mt-3 mb-3">
                                            <i class="la la-plug"></i> Open API Fetcher
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="card">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync AA Surveys</p>
                                        <a href="{{ route('api.aa-survey-sync') }}" class="btn btn-info btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-list-alt"></i> Sync AA Surveys
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div> --}}

                        <div class="row row-card-no-pd">
                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Refresh Token</p>
                                        <a href="{{ route('api.aa-feed.login-token') }}" class="btn btn-warning btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-key"></i> Refresh Token
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1"> Sync Surveys</p>
                                        <a href="{{ route('api.aa-feed.surveys') }}" class="btn btn-primary btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-cloud-download"></i> Sync Surveys
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync Qualifications</p>
                                        <a href="{{ route('api.aa-feed.qualifications') }}" class="btn btn-success btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-check-square-o"></i> Sync Qualifications
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1"> Sync Quotas</p>
                                        <a href="{{ route('api.aa-feed.quotas') }}" class="btn btn-info btn-full text-left mt-3 mb-3 dashboard-sync-link">
                                            <i class="la la-bar-chart"></i> SyncQuotas
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="tab-pane fade" id="tab-mx-hbg" role="tabpanel" aria-labelledby="mx-hbg-tab">
                        <div class="row row-card-no-pd">
                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync Countries</p>
                                        <a href="{{route('countries.sync')}}" class="btn btn-primary btn-full text-left mt-3 mb-3"><i class="la la-plus"></i> Add Countries</a>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync Languages</p>
                                        <a href="{{route('languages.sync')}}" class="btn btn-primary btn-full text-left mt-3 mb-3"><i class="la la-plus"></i> Add Languages</a>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync Questions</p>

                                        <a href="javascript:void(0);"
                                            data-toggle="modal"
                                            data-target="#syncQuestionModal"
                                            class="btn btn-primary btn-full text-left mt-3 mb-3">
                                            <i class="la la-refresh"></i> Sync Questions
                                        </a>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="card mb-0">
                                    <div class="card-body">
                                        <p class="fw-bold mt-1">Sync Surveys</p>

                                        <button type="button"
                                            class="btn btn-primary btn-full text-left mt-3 mb-3"
                                            data-toggle="modal"
                                            data-target="#syncSurveyModal">
                                            <i class="la la-refresh"></i> Sync Surveys
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @endif
        <div class="row row-card-no-pd">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-body">
                        <p class="fw-bold mt-1">Total Project</p>
                        <h4><b>{{$projectCount->total_count}}</b></h4>
                    </div>
                    <div class="card-footer">
                        <ul class="nav">
                             @if (auth()->user()->hasRole('Admin') || auth()->user()->hasRole('SuperAdmin'))
                            <li class="nav-item">Total Assign Vendor: {{$totalVendorAssign}} </li>
                            @endif
                            <li class="nav-item"> Total Assign Project: {{$totalAssignProject}}</li>
                        </ul>
                    </div>
                </div>
            </div>
            <div class="col-md-5">
                <div class="card">
                    <div class="card-body">
                        <div class="progress-card">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">Complete</span>
                                <span class="text-muted fw-bold"> {{$projectCount->complete_count}}</span>
                            </div>
                            <div class="progress mb-2" style="height: 7px;">
                                <div class="progress-bar bg-success" role="progressbar" style="width: {{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->complete_count)}}%" aria-valuenow="{{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->complete_count)}}" aria-valuemin="0" aria-valuemax="100" data-toggle="tooltip" data-placement="top" title="{{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->complete_count)}}%"></div>
                            </div>
                        </div>
                        <div class="progress-card">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">Terminate</span>
                                <span class="text-muted fw-bold">{{$projectCount->terminate_count}}</span>
                            </div>
                            <div class="progress mb-2" style="height: 7px;">
                                <div class="progress-bar bg-info" role="progressbar" style="width: {{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->terminate_count)}}%" aria-valuenow="60" aria-valuemin="0" aria-valuemax="100" data-toggle="tooltip" data-placement="top" title="{{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->terminate_count)}}%"></div>
                            </div>
                        </div>
                        <div class="progress-card">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">Quotafull</span>
                                <span class="text-muted fw-bold">{{$projectCount->quotafull_count}}</span>
                            </div>
                            <div class="progress mb-2" style="height: 7px;">
                                <div class="progress-bar bg-primary" role="progressbar" style="width: {{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->quotafull_count)}}%" aria-valuenow="70" aria-valuemin="0" aria-valuemax="100" data-toggle="tooltip" data-placement="top" title="{{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->quotafull_count)}}%"></div>
                            </div>
                        </div>
                        <div class="progress-card">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">Quality</span>
                                <span class="text-muted fw-bold">{{$projectCount->quality_count}}</span>
                            </div>
                            <div class="progress mb-2" style="height: 7px;">
                                <div class="progress-bar bg-warning" role="progressbar" style="width: {{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->quality_count)}}%" aria-valuenow="60" aria-valuemin="0" aria-valuemax="100" data-toggle="tooltip" data-placement="top" title="{{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->quality_count)}}%"></div>
                            </div>
                        </div>
                        <div class="progress-card">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">Pending</span>
                                <span class="text-muted fw-bold">{{$projectCount->in_progress_count}}</span>
                            </div>
                            <div class="progress mb-2" style="height: 7px;">
                                <div class="progress-bar bg-danger" role="progressbar" style="width: {{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->in_progress_count)}}%" aria-valuenow="60" aria-valuemin="0" aria-valuemax="100" data-toggle="tooltip" data-placement="top" title="{{\App\Models\Proof::projectPercentage($projectCount->total_count, $projectCount->in_progress_count)}}%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            @if (auth()->user()->hasRole('Admin') || auth()->user()->hasRole('SuperAdmin'))
            <div class="col-md-3">
                <div class="card card-stats">
                    <div class="card-body">
                        <p class="fw-bold mt-1">Project Status</p>
                        <div class="row">
                            <div class="col-5">
                                <div class="icon-big text-center icon-warning">
                                    <i class="la la-play text-warning"></i>
                                </div>
                            </div>
                            <div class="col-7 d-flex align-items-center">
                                <div class="numbers">
                                    <p class="card-category">Live Project</p>
                                    <h4 class="card-title">{{$surveysCount ? $surveysCount['live'] : 0}}</h4>
                                </div>
                            </div>
                        </div>
                        <hr>
                        <div class="row">
                            <div class="col-5">
                                <div class="icon-big text-center">
                                    <i class="la la-pause text-primary"></i>
                                </div>
                            </div>
                            <div class="col-7 d-flex align-items-center">
                                <div class="numbers">
                                    <p class="card-category">Pause Project</p>
                                    <h4 class="card-title">{{$surveysCount ? $surveysCount['pause'] : 0}}</h4>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
            @endif
        </div>
                    {{-- <div class="card-footer">
                        <ul class="nav">
                            <li class="nav-item"><a class="btn btn-default btn-link" href="#"><i class="la la-history"></i> History</a></li>
                            <li class="nav-item ml-auto"><a class="btn btn-default btn-link" href="#"><i class="la la-refresh"></i> Refresh</a></li>
                        </ul>
                    </div> --}}
    </div>
</div>
<!----- survey sync modal ------>
<div class="modal fade" id="syncSurveyModal" tabindex="-1" role="dialog"
    aria-labelledby="syncSurveyModalLabel" aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">

            <div class="modal-header bg-primary">
                <h6 class="modal-title" id="syncSurveyModalLabel">
                    <i class="la la-refresh"></i> Sync Surveys
                </h6>

                <button type="button" class="close" data-dismiss="modal"
                    aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
             <div class="modal-body text-center">
                <div class="row mt-2">
                    @foreach($suppliers as $supplier)
                    <div class="col-md-3 ml-3">
                        <form action="{{ route('surveys.sync') }}" method="GET" class="d-inline sync-form">
                            <input type="hidden" name="supplier_id" value="{{ $supplier->id }}">

                            <button type="submit" class="btn btn-sm btn-success mb-2">
                                <i class="la la-refresh"></i>
                                {{ $supplier->name }} - {{ $supplier->code }}
                            </button>
                        </form>
                    </div>
                    @endforeach
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!----- qualification sync modal ------>
<div class="modal fade" id="syncQuestionModal" tabindex="-1" role="dialog"
    aria-labelledby="syncQuestionModalLabel" aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">

            <div class="modal-header bg-primary">
                <h6 class="modal-title" id="syncQuestionModalLabel">
                    <i class="la la-refresh"></i> Sync Questions
                </h6>

                <button type="button" class="close" data-dismiss="modal"
                    aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>

            <div class="modal-body text-center">
                <div class="row mt-2">

                    @foreach($suppliers as $supplier)
                        <div class="col-md-3 ml-3">
                            <form action="{{ route('questions.sync') }}"
                                method="GET"
                                class="d-inline sync-form">

                                <input type="hidden"
                                    name="supplier_id"
                                    value="{{ $supplier->id }}">

                                <button type="submit"
                                    class="btn btn-sm btn-success mb-2">
                                    <i class="la la-refresh"></i>
                                    {{ $supplier->name }} - {{ $supplier->code }}
                                </button>

                            </form>
                        </div>
                    @endforeach

                </div>
            </div>

            <div class="modal-footer">
                <button type="button"
                    class="btn btn-secondary"
                    data-dismiss="modal">
                    Close
                </button>
            </div>

        </div>
    </div>
</div>


@endsection
@push('scripts')
<script>
    $(document).on('submit', '.sync-form', function () {
        $('#syncLoader').show();

        $(this).find('button[type="submit"]')
            .prop('disabled', true);
    });

    $(document).on('click', '.dashboard-sync-link', function () {
        $('#syncLoader').show();
    });

    (function () {
        var storageKey = 'dashboard_sync_active_tab';
        var savedTab = window.localStorage ? localStorage.getItem(storageKey) : null;
        if (savedTab && $('#dashboardSyncTabs a[href="' + savedTab + '"]').length) {
            $('#dashboardSyncTabs a[href="' + savedTab + '"]').tab('show');
        }

        $('#dashboardSyncTabs a[data-toggle="tab"]').on('shown.bs.tab', function (e) {
            if (window.localStorage) {
                localStorage.setItem(storageKey, $(e.target).attr('href'));
            }
        });
    })();
</script>
@endpush

