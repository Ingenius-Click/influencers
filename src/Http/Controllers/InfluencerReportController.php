<?php

namespace Ingenius\Influencers\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Response;
use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Core\Http\Controllers\Controller;
use Ingenius\Influencers\Exports\InfluencerReportXlsx;
use Ingenius\Influencers\Http\Requests\InfluencerReportRequest;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Services\InfluencerReportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InfluencerReportController extends Controller
{
    use AuthorizesRequests;

    public function index(InfluencerReportRequest $request, InfluencerReportService $service): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'viewReport', Influencer::class);

        return Response::api(
            message: __('influencers::messages.report_fetched'),
            data: $service->build(Carbon::parse($request->validated('from')), Carbon::parse($request->validated('to')))->values(),
        );
    }

    public function export(InfluencerReportRequest $request, InfluencerReportService $service, InfluencerReportXlsx $export): StreamedResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'viewReport', Influencer::class);

        $from = Carbon::parse($request->validated('from'));
        $to = Carbon::parse($request->validated('to'));
        $rows = $service->build($from, $to);

        return response()->streamDownload(
            fn () => $export->write($rows, 'php://output'),
            "influencers-report-{$from->toDateString()}-{$to->toDateString()}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
