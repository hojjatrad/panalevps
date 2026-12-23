<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Services\Reports\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

final class ReportController extends Controller
{
    public function __invoke(Request $request, ReportService $reports): Response
    {
        $admin = $this->need('reports.view');
        $bot = $request->integer('bot') ?: null;
        $bot !== null && $this->needBot($bot);
        $reports = $reports->forAdmin($admin, $bot);
        $period = in_array($request->query('period'), ['today', 'yesterday', 'week', 'month', 'quarter', 'year', 'custom'], true) ? (string) $request->query('period') : 'month';
        [$from, $to] = ReportService::range($period, (string) $request->query('from'), (string) $request->query('to'));
        // بازه قبلی هم‌اندازه برای مقایسه رشد
        $length = (int) $from->diffInSeconds($to);
        $whole = empty($admin->bot_ids) && $bot === null;

        return Inertia::render('Reports/Index', [
            'period' => $period, 'from' => $request->query('from'), 'to' => $request->query('to'), 'bot' => $bot, 'bots' => $this->bots(), 'whole' => $whole,
            'summary' => $reports->summary($from, $to), 'previous' => $reports->summary($from->subSeconds($length), $from),
            'chart' => Inertia::defer(fn (): array => $reports->daily($from, $to), 'chart'),
            'products' => Inertia::defer(fn (): Collection => $reports->byProduct($from, $to, 15), 'tables'), 'gateways' => Inertia::defer(fn (): Collection => $reports->byGateway($from, $to), 'tables'),
            'by_bot' => Inertia::defer(fn (): Collection => $reports->byBot($from, $to), 'tables'),
            'servers' => $whole ? Inertia::defer(fn (): Collection => $reports->byServer($from, $to), 'tables') : null, 'resellers' => $whole ? Inertia::defer(fn (): Collection => $reports->byReseller($from, $to), 'tables') : null,
        ]);
    }
}
