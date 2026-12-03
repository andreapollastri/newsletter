<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\DashboardStatistics;
use App\Support\Timezones;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardStatistics $statistics): Response|RedirectResponse
    {
        $user = $request->user();

        // 2.x: people without the dashboard land on their campaigns.
        if (! $user->can('dashboard.view')) {
            return redirect()->route('campaigns.index');
        }

        $period = in_array($request->query('period'), DashboardStatistics::PERIODS, true) ? (string) $request->query('period') : '1m';
        $campaignId = $request->query('campaign') ?: null;
        $zone = Timezones::forUser($user);

        return Inertia::render('dashboard', [
            'filters' => ['period' => $period, 'campaign' => $campaignId],
            'campaigns' => Campaign::query()->orderBy('name')->get(['id', 'name']),
            'stats' => $statistics->summary($period, $campaignId),
            'chart' => $statistics->chart($period, $campaignId, $zone),
            'latest' => $statistics->latestMessages($campaignId),
            'zone' => $zone,
        ]);
    }
}
