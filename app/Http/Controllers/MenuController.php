<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\CropYear;
use App\Models\WeekNo;
use App\Models\Summary;
use App\Models\ConsolidatedUpload;
use App\Models\Quedan;
use App\Models\Molass;
use App\Models\QuedanPrice;
use App\Models\MolassesPrice;
use App\Models\User;
use App\Models\SystemSetting;
use App\Models\LoanSetting;
use App\Models\CashAdvanceAmortization;
use App\Models\CashAdvanceDeduction;
use App\Services\PlanterProceeds;
use App\Support\PdfParts;
use App\Models\TruckingAllowance;
use App\Models\AuditLog;
use App\Models\PlanterProfile;
use App\Models\VoucherBatch;
use App\Models\VoucherBatchItem;
use App\Services\PlanterProfileSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MenuController extends Controller
{

    public function adminDashboard()
    {
        $stats = [
            'totalUsers' => User::count(),
            'totalPlanters' => Summary::distinct('planter_code')->count(),
            'totalRecords' => Summary::count(),
            'latestBackup' => 'Never',
        ];
        
        return view('menu.admin-dashboard', compact('stats'));
    }

    public function adminSettings()
    {
        return view('menu.admin-settings');
    }

    public function getSettingsData()
    {
        $settings = SystemSetting::getAllSettings();
        return response()->json($settings);
    }

    public function updateSetting(Request $request)
    {
        $request->validate([
            'key' => 'required|string',
            'value' => 'required',
        ]);

        $oldValue = SystemSetting::get($request->key);
        SystemSetting::set($request->key, $request->value);
        
        AuditLog::log('update', 'settings', 'Updated setting: ' . $request->key, [
            'old' => $oldValue,
            'new' => $request->value
        ]);
        
        Log::info('Setting updated: ' . $request->key . ' by user: ' . auth()->user()->username);
        
        return response()->json(['message' => 'Setting updated successfully']);
    }

    public function systemInfo()
    {
        $info = [
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'database' => DB::connection()->getDatabaseName(),
            'storage' => disk_free_space(storage_path()) / 1024 / 1024 . ' MB free',
        ];
        
        return view('menu.system-info', compact('info'));
    }

    public function toggleMaintenance(Request $request)
    {
        $newState = !SystemSetting::get('maintenance_mode', false);
        SystemSetting::set('maintenance_mode', $newState ? '1' : '0');
        
        AuditLog::log($newState ? 'enable' : 'disable', 'maintenance', 
            $newState ? 'Maintenance mode enabled' : 'Maintenance mode disabled', [
            'message' => $request->maintenance_message ?? null
        ]);
        
        return response()->json(['message' => 'Maintenance mode updated']);
    }

    public function clearCache(Request $request)
    {
        Artisan::call('cache:clear');
        Artisan::call('view:clear');
        Artisan::call('route:clear');
        Artisan::call('config:clear');
        
        AuditLog::log('maintenance', 'system', 'All caches cleared');
        
        return response()->json(['message' => 'All caches cleared successfully']);
    }

    public function createBackup(Request $request)
    {
        Artisan::call('backup:run');
        
        AuditLog::log('maintenance', 'system', 'System backup created');
        
        return response()->json(['message' => 'Backup created successfully']);
    }

    public function dashboard()
    {
        $tabs = \App\Services\DashboardAnalytics::tabsFor(\App\Services\DashboardAnalytics::accessFor(auth()->user()));
        return view('menu.dashboard', compact('tabs'));
    }

    public function summaryReport(Request $request)
    {
        $perPage = $request->get('per_page', 50);
        
        $summaries = Summary::select('id', 'crop_year', 'week_no', 'planter_code', 'planter_name', 'net_cane', 'net_amount')
            ->orderBy('id', 'desc')
            ->paginate($perPage)
            ->withQueryString();
        
        $cropYears = CropYear::orderBy('crop_year')->pluck('crop_year');
        
        return view('menu.summaryReport', compact('summaries', 'cropYears'));
    }

    public function summaryReportData(Request $request)
    {
        $cropYear = $request->get('crop_year');
        $weekFrom = $request->get('week_from');
        $weekTo = $request->get('week_to');
        $search = $request->get('search');
        $perPage = $request->get('per_page', 50);
        $sortField = $request->get('sort_field', 'id');
        $sortDirection = $request->get('sort_direction', 'desc');
        
        $allowedSortFields = ['id', 'crop_year', 'week_no', 'planter_code', 'planter_name', 'net_cane', 'net_amount'];
        if (!in_array($sortField, $allowedSortFields)) {
            $sortField = 'id';
        }
        if (!in_array($sortDirection, ['asc', 'desc'])) {
            $sortDirection = 'desc';
        }
        
        $query = Summary::select('id', 'crop_year', 'week_no', 'planter_code', 'planter_name', 'net_cane', 'net_amount');
        
        if ($cropYear) {
            $query->where('crop_year', $cropYear);
        }
        if ($weekFrom && $weekTo) {
            $query->whereBetween('week_no', [$weekFrom, $weekTo]);
        } elseif ($weekFrom) {
            $query->where('week_no', '>=', $weekFrom);
        } elseif ($weekTo) {
            $query->where('week_no', '<=', $weekTo);
        }
        if ($search) {
            $query->where(function($q) use ($search) {
                $q->where('planter_name', 'LIKE', "%{$search}%")
                  ->orWhere('planter_code', 'LIKE', "%{$search}%")
                  ->orWhere('crop_year', 'LIKE', "%{$search}%");
            });
        }
        
        $summaries = $query->orderBy($sortField, $sortDirection)->paginate($perPage);
        
        return response()->json([
            'data' => $summaries->items(),
            'total' => $summaries->total(),
            'current_page' => $summaries->currentPage(),
            'last_page' => $summaries->lastPage(),
            'per_page' => $summaries->perPage(),
        ]);
    }

    public function getWeeksByCropYear(Request $request)
    {
        $cropYear = $request->get('crop_year');
        
        if (!$cropYear) {
            return response()->json(['weeks' => []]);
        }
        
        $weeks = Summary::where('crop_year', $cropYear)
            ->select('week_no')
            ->distinct()
            ->orderBy('week_no')
            ->pluck('week_no');
        
        return response()->json(['weeks' => $weeks]);
    }

    public function previewPDF(Request $request)
    {
        return $this->summaryPdf($request, false);
    }

    public function downloadPDF(Request $request)
    {
        return $this->summaryPdf($request, true);
    }

    /**
     * Summary Report PDF: every matching row (no 500-row cap), in parts for large crop years
     */
    private function summaryPdf(Request $request, bool $download)
    {
        $download = $download || $request->boolean('download');
        $cropYear = $request->input('crop_year');
        $weekFrom = $request->input('week_from');
        $weekTo = $request->input('week_to');

        $query = Summary::where('crop_year', $cropYear);
        if ($weekFrom && $weekTo) {
            // Week numbers are stored as text; compare as numbers so 1-10 includes weeks 2-9
            $query->whereRaw('CAST(week_no AS UNSIGNED) BETWEEN ? AND ?', [(int) $weekFrom, (int) $weekTo]);
        }
        $all = $query->orderByRaw('CAST(week_no AS UNSIGNED)')->orderBy('id')->get();

        $parts = PdfParts::make($request, $all, 800, 'rows');
        if ($parts->wantsInfo($request)) {
            return $parts->info();
        }

        AuditLog::log($download ? 'download' : 'preview', 'reports', ($download ? 'Downloaded' : 'Previewed') . ' summary PDF', [
            'crop_year' => $cropYear,
            'weeks' => $weekFrom . ' - ' . $weekTo,
            'rows' => $all->count(),
            'part' => $parts->label() ?: 'whole',
        ]);

        $pdf = Pdf::loadView('modal.viewSummaryPdf', [
            'summaries' => $parts->items(),
            'offset' => $parts->offset(),
            'partLabel' => $parts->label(),
            'cropYear' => $cropYear,
            'weekFrom' => $weekFrom,
            'weekTo' => $weekTo,
        ])->setPaper('a4', 'portrait');

        $filename = $parts->filename('summary-report');

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    public function getPlanterNames(Request $request)
{
    $cropYear = $request->input('crop_year');
    $weekFrom = $request->input('week_from');
    $weekTo = $request->input('week_to');

    // Print Vouchers by Week Bought: the planters with a quedan or molasses bought in the week
    if ($cropYear && $request->filled('bought_week')) {
        $boughtWeek = (int) $request->input('bought_week');
        $planters = Quedan::notPending()->where('crop_year', $cropYear)->boughtInWeek($cropYear, $boughtWeek)
            ->select('planter_code', 'planter_name')->distinct()->get()
            ->concat(Molass::notPending()->where('crop_year', $cropYear)->boughtInWeek($cropYear, $boughtWeek)
                ->select('planter_code', 'planter_name')->distinct()->get())
            // Planters with only a trucking allowance that week get a voucher too
            ->concat(ConsolidatedUpload::where('crop_year', $cropYear)
                ->whereIn('week_no', [(string) $boughtWeek, str_pad((string) $boughtWeek, 2, '0', STR_PAD_LEFT)])
                ->select('planter_code', 'planter_name')->distinct()->get())
            ->concat(TruckingAllowance::where('crop_year', $cropYear)
                ->whereIn('week_no', [(string) $boughtWeek, str_pad((string) $boughtWeek, 2, '0', STR_PAD_LEFT)])
                ->select('planter_code', 'planter_name')->distinct()->get())
            ->unique(fn ($p) => PlanterProfileSync::key($p->planter_code))
            ->sortBy('planter_name')
            ->values();
        if ($request->boolean('exclude_generated')) {
            $generated = VoucherBatchItem::where('crop_year', $cropYear)
                ->where(fn ($q) => $q->where('bought_week', $boughtWeek)
                    ->orWhere(fn ($old) => $old->whereNull('bought_week')->where('week_from', '<=', $boughtWeek)->where('week_to', '>=', $boughtWeek)))
                ->pluck('planter_code')
                ->mapWithKeys(fn ($code) => [PlanterProfileSync::key($code) => true]);
            $planters = $planters->reject(fn ($p) => $generated->has(PlanterProfileSync::key($p->planter_code)))->values();
        }

        return response()->json($planters);
    }

    Log::info('Fetching planter names', [
        'crop_year' => $cropYear,
        'week_from' => $weekFrom,
        'week_to' => $weekTo
    ]);
    
    if (!$cropYear || !$weekFrom || !$weekTo) {
        return response()->json([]);
    }

    $from = min((int) $weekFrom, (int) $weekTo);
    $to = max((int) $weekFrom, (int) $weekTo);
    $weekValues = collect(range($from, $to))
        ->flatMap(fn ($week) => [(string) $week, str_pad((string) $week, 2, '0', STR_PAD_LEFT)])
        // Strict: a loose unique() treats "3" and "03" as equal and drops the padded spelling
        ->uniqueStrict()
        ->values()
        ->all();
    
    // Get unique planter codes with names from quedans (bought only, as on the voucher)
     $quedanPlanters = Quedan::notPending()->where('crop_year', $cropYear)
        ->whereIn('week_no', $weekValues)
        ->select('planter_code', 'planter_name')
        ->distinct()
        ->get();
    
    Log::info('Quedan planters found: ' . $quedanPlanters->count());
    
    // Get unique planter codes with names from molasses (bought only, as on the voucher)
    $molassesPlanters = Molass::notPending()->where('crop_year', $cropYear)
        ->whereIn('week_no', $weekValues)
        ->select('planter_code', 'planter_name')
        ->distinct()
        ->get();
    
    Log::info('Molasses planters found: ' . $molassesPlanters->count());
    
    // Get unique planter codes with names from consolidated uploads
    $consolidatedPlanters = ConsolidatedUpload::where('crop_year', $cropYear)
        ->whereIn('week_no', $weekValues)
        ->select('planter_code', 'planter_name')
        ->distinct()
        ->get();
    
    Log::info('Consolidated planters found: ' . $consolidatedPlanters->count());
    
    // Merge all planters and get unique by planter_code
    $allPlanters = collect();
    
    if ($quedanPlanters->isNotEmpty()) {
        $allPlanters = $allPlanters->concat($quedanPlanters);
    }
    
    if ($molassesPlanters->isNotEmpty()) {
        $allPlanters = $allPlanters->concat($molassesPlanters);
    }
    
    if ($consolidatedPlanters->isNotEmpty()) {
        $allPlanters = $allPlanters->concat($consolidatedPlanters);
    }
    
    // Remove duplicates by planter_code
    $allPlanters = $allPlanters->unique('planter_code')
        ->sortBy('planter_name')
        ->values();

    // Print Vouchers: leave out planters already in a generated voucher group for any of these weeks
    if ($request->boolean('exclude_generated')) {
        $generated = VoucherBatchItem::where('crop_year', $cropYear)
            ->where('week_from', '<=', $to)
            ->where('week_to', '>=', $from)
            ->pluck('planter_code')
            ->mapWithKeys(fn ($code) => [PlanterProfileSync::key($code) => true]);
        $allPlanters = $allPlanters
            ->reject(fn ($p) => $generated->has(PlanterProfileSync::key($p->planter_code)))
            ->values();
    }
    
    Log::info('Total unique planters: ' . $allPlanters->count());
    
    return response()->json($allPlanters);
}


    public function printVoucher(Request $request)
{
    $cropYear = CropYear::pluck('crop_year');
    
    // Get week numbers sorted numerically
    $weekNos = WeekNo::select('week_no')
        ->distinct()
        ->orderByRaw('CAST(week_no AS UNSIGNED) ASC')  // Sort numerically
        ->pluck('week_no');
    
    $selectedCropYear = $request->input('crop_year');
    $weekFrom = $request->input('week_from');
    $weekTo = $request->input('week_to');
    $selectedPlanters = $request->input('planter_name');

    $planterNames = collect([]);
    // "Week Bought" options per crop year, the same as the Quedan & Molasses Registry
    $boughtWeeks = $cropYear->mapWithKeys(fn ($year) => [(string) $year => WeekNo::boughtWeekOptions((string) $year, true)]);

    return view('menu.printVoucher', compact(
        'cropYear', 'weekNos', 'selectedCropYear', 'weekFrom', 'weekTo',
        'planterNames', 'selectedPlanters', 'boughtWeeks'
    ));
}


/**
 * The vouchers of a request: a generated group (all, one item or some planters), a Week Bought, or a week range.
 * Shared by the Check Voucher PDF and the Voucher Register so both list the same vouchers.
 *
 * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection, 2: array}
 */
private function voucherRecords(Request $request): array
{
    $cropYear = $request->input('crop_year');
    $weekFrom = $request->input('week_from');
    $weekTo = $request->input('week_to');
    $planterNames = $request->input('planter_name');
    $receivers = collect();

    // A generated group prints its own planters (all, or the ones asked for), with the person
    // authorized to receive each voucher printed in place of the planter's name
    if ($request->filled('batch_id')) {
        $batch = VoucherBatch::findOrFail($request->input('batch_id'));
        $items = $batch->items()->get();
        // One voucher of the group (Print on its row), or the planters asked for
        if ($request->filled('item_id')) {
            $items = $items->where('id', (int) $request->input('item_id'));
        } elseif (!empty($planterNames)) {
            $items = $items->whereIn('planter_code', (array) $planterNames);
        }
        $cropYear = $batch->crop_year;
        $weekFrom = $batch->week_from;
        $weekTo = $batch->week_to;
        $planterNames = $items->pluck('planter_code')->unique()->values()->all() ?: ['__none__'];
        // Week Bought groups: the receiver belongs to the voucher (one per planter; per-quedan rows of earlier
        // groups count for their planter). Rows without a voucher key (older groups) are one per planter.
        $receivers = $items->whereNotNull('receiver_name')->whereNotNull('voucher_key')
            ->mapWithKeys(fn ($i) => [strtok((string) $i->voucher_key, '#') => $i->receiver_name])
            ->union($items->whereNotNull('receiver_name')->whereNull('voucher_key')->pluck('receiver_name', 'planter_code'));
    }

    // Groups generated by Week Bought print the quedans / molasses bought in the week with their weeks'
    // trucking allowance, one voucher per quedan; older groups (and week-range requests) print by week range
    $boughtWeek = isset($batch) ? $batch->bought_week : $request->input('bought_week');
    $summaryData = $boughtWeek
        ? PlanterProceeds::summaryByBoughtWeek($cropYear, $boughtWeek, $planterNames)
        : PlanterProceeds::summary($cropYear, $weekFrom, $weekTo, $planterNames);
    // Week Bought vouchers are one per planter (voucher key = planter key). Groups generated earlier with one
    // row per quedan ("123#q45") print their planter's voucher once.
    $keys = isset($batch)
        ? $items->pluck('voucher_key')->filter()->map(fn ($k) => strtok((string) $k, '#'))->unique()->flip()
        : collect();
    if (isset($batch) && $batch->bought_week && $keys->isNotEmpty()) {
        // Exactly the group's vouchers
        $summaryData = $summaryData->filter(fn ($r) => $keys->has(strtok((string) ($r['voucher_key'] ?? ''), '#')))->values();
    } elseif (isset($batch) && !$batch->bought_week) {
        $summaryData = $summaryData->sortBy(fn ($r) => mb_strtoupper(trim((string) $r['planter_name'])))->values();
    }

    // The planter profile's authorized person receives the voucher unless one was set on the voucher itself
    $authorized = PlanterProfile::authorizedPersons($summaryData->pluck('planter_code'));
    foreach ($summaryData as $record) {
        $code = (string) $record['planter_code'];
        $name = $authorized[PlanterProfileSync::key($code)] ?? null;
        if ($name !== null && !$receivers->has((string) ($record['voucher_key'] ?? '')) && !$receivers->has($code)) {
            $receivers->put($code, $name);
        }
    }

    return [$summaryData, $receivers, ['crop_year' => $cropYear, 'week_from' => $weekFrom, 'week_to' => $weekTo, 'bought_week' => $boughtWeek, 'planters' => $planterNames, 'batch' => $batch ?? null]];
}

public function voucherPDF(Request $request)
{
    [$summaryData, $receivers, $scope] = $this->voucherRecords($request);
    ['crop_year' => $cropYear, 'week_from' => $weekFrom, 'week_to' => $weekTo, 'planters' => $planterNames] = $scope;

    // One voucher page per planter. Smaller parts avoid production proxy timeouts
    // and memory exhaustion on shared hosting.
    $parts = PdfParts::make($request, $summaryData, 30, 'planters');
    if ($parts->wantsInfo($request)) {
        return $parts->info();
    }
    $summaryData = $parts->items();

    AuditLog::log('print', 'voucher', 'Generated voucher PDF from quedan and molasses data', [
        'crop_year' => $cropYear,
        'weeks' => $weekFrom . ' - ' . $weekTo,
        'planters' => $planterNames ? count((array)$planterNames) : 'all',
        'batch_id' => $request->input('batch_id'),
        'part' => $parts->label() ?: 'whole',
    ]);

    // Loan and Cash Advance payments are filled in by PlanterProceeds
    $autoDeduct = LoanSetting::get('auto_deduct', true);

    // Printed on the pre-printed Metrobank check-voucher form: 11 in x 23 cm, landscape (dompdf turns the
    // portrait sheet given here: 23 cm across, 11 in long)
    $form = config('kusugpa.voucher_form', []);
    $cm = fn ($value) => (float) $value * 72 / 2.54;
    $paper = [0, 0, $cm($form['paper_height_cm'] ?? 23), $cm($form['paper_width_cm'] ?? 27.94)];
    $pdf = Pdf::loadView('pdf.voucher', [
        'summaryData' => $summaryData,
        'autoDeduct' => $autoDeduct,
        // A voucher with an authorized receiver prints that name in place of the planter's
        'receivers' => $receivers,
        // Voucher and check date: the day the group was generated (today for a voucher outside a group)
        'voucherDate' => $scope['batch']?->created_at ?? now(),
    ])->setPaper($paper, 'landscape');
    return $request->boolean('download') ? $pdf->download($parts->filename('voucher')) : $pdf->stream($parts->filename('voucher-preview'));
}

/**
 * Voucher Register: one row per Check Voucher of the selection (group, Week Bought or weeks) with every
 * amount of the voucher (sugar, liens, service charge split into the per-LKG rate and the 7.00/ton trans-code charge,
 * insurance, tax, molasses, trucking, fuel, accounts applied, net paid) and the totals, to check them row by row
 */
public function voucherRegister(Request $request)
{
    [$records, , $scope] = $this->voucherRecords($request);
    $r2 = fn ($v) => round((float) $v, 2);

    $rows = $records->map(function ($record) use ($r2) {
        $p = PlanterProceeds::compute($record);
        $additional = $r2($p['trucking_additional_charge']);
        return [
            'code' => trim((string) $record['planter_code']),
            'name' => trim((string) $record['planter_name']),
            'qdn' => implode(', ', array_filter($record['qdn_nos'] ?? [])),
            'lkg_gross' => round((float) $p['sugar_lkg'], 3),
            'lkg_net' => round((float) $p['quedan_a_lkg'] + (float) $p['quedan_b_lkg'] + (float) $p['quedan_d_lkg'], 3),
            'sugar' => $r2($p['quedanGrossProceeds']),
            'liens' => $r2($p['quedanTotalLiens'] + $p['molasses_liens']),
            'svc_sugar' => $r2($p['quedanTotalServiceCharge'] - $additional),
            'svc_addl' => $additional,
            'ins_sugar' => $r2($p['quedanTotalInsurance']),
            'tax_sugar' => $r2($p['quedanTotalTax']),
            'mol_mt' => round((float) $p['mol_net'], 3),
            'mol' => $r2($p['molasses_gross']),
            'svc_mol' => $r2($p['molasses_service']),
            'ins_mol' => $r2($p['molasses_insurance']),
            'tax_mol' => $r2($p['molasses_tax']),
            'trucking' => $r2($p['consolidated_display']),
            'fuel_issued' => $r2($p['consolidated_fuel_amount']),
            'net' => $r2($p['totalNetProceeds']),
            'loan' => $r2($p['loanPayment']),
            'ca' => $r2($p['caPayment']),
            'others' => $r2($p['othersPayment']),
            'fuel_ac' => $r2($p['fuelPayment']),
            'net_paid' => $r2($p['netProceedsPaid']),
        ];
    })->values();

    $sumColumns = ['lkg_gross', 'lkg_net', 'sugar', 'liens', 'svc_sugar', 'svc_addl', 'ins_sugar', 'tax_sugar', 'mol_mt', 'mol', 'svc_mol',
        'ins_mol', 'tax_mol', 'trucking', 'fuel_issued', 'net', 'loan', 'ca', 'others', 'fuel_ac', 'net_paid'];
    $totals = collect($sumColumns)->mapWithKeys(fn ($c) => [$c => round($rows->sum($c), in_array($c, ['lkg_gross', 'lkg_net', 'mol_mt'], true) ? 3 : 2)])->all();

    $label = $scope['bought_week']
        ? 'BOUGHT WEEK ' . $scope['bought_week']
        : 'WEEK ' . $scope['week_from'] . ($scope['week_to'] != $scope['week_from'] ? ' - ' . $scope['week_to'] : '');

    AuditLog::log('print', 'voucher', 'Generated voucher register', [
        'crop_year' => $scope['crop_year'],
        'period' => $label,
        'batch_id' => $request->input('batch_id'),
        'vouchers' => $rows->count(),
    ]);

    $pdf = Pdf::loadView('pdf.voucher-register', [
        'pages' => $rows->chunk(24)->values(),
        'rows' => $rows,
        'totals' => $totals,
        'cropYear' => $scope['crop_year'],
        'periodLabel' => $label,
        'generatedAt' => now()->format('m-d-Y h:i A'),
        'org' => config('kusugpa'),
    ])->setPaper('legal', 'landscape');

    $filename = 'voucher-register-' . $scope['crop_year'] . '-' . strtolower(str_replace(' ', '-', $label)) . '.pdf';

    return $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
}

 public function dashboardData(Request $request)
{
    $filterCropYear = $request->get('crop_year');
    $filterWeekNo = $request->get('week_no');
    
    $allCropYears = CropYear::orderBy('crop_year')->pluck('crop_year');
    $currentCropYear = $filterCropYear ?? ConsolidatedUpload::orderBy('crop_year', 'desc')->value('crop_year');
    
    if (!$currentCropYear) {
        $currentCropYear = $allCropYears->last() ?? '20232024';
    }
    
    $consolidatedQuery = ConsolidatedUpload::where('crop_year', $currentCropYear);
    if ($filterWeekNo) {
        $consolidatedQuery->where('week_no', $filterWeekNo);
    }
    
    $totalTAWT = (clone $consolidatedQuery)->sum(DB::raw('CAST(ta_wt AS DECIMAL(12,3))'));
    $totalSummary = (clone $consolidatedQuery)->sum(DB::raw('CAST(total_summary AS DECIMAL(12,2))'));
    $activePlantersCount = (clone $consolidatedQuery)->distinct('planter_code')->count('planter_code');
    
    $totalPlanters = PlanterProfile::where('status', 'active')->distinct('planter_code')->count('planter_code');
    
    $previousCropYear = ConsolidatedUpload::where('crop_year', '<', $currentCropYear)
        ->orderBy('crop_year', 'desc')->value('crop_year');
    
    $previousYearQuery = ConsolidatedUpload::where('crop_year', $previousCropYear);
    if ($filterWeekNo) $previousYearQuery->where('week_no', $filterWeekNo);
    $lastYearTAWT = $previousCropYear ? (clone $previousYearQuery)->sum(DB::raw('CAST(ta_wt AS DECIMAL(12,3))')) : 0;
    
    $caneChange = $lastYearTAWT > 0 ? (($totalTAWT - $lastYearTAWT) / $lastYearTAWT) * 100 : 0;
    // Week numbers are text: the highest is found as a number, or "9" would beat "10"
    $maxWeek = (int) ConsolidatedUpload::where('crop_year', $currentCropYear)->pluck('week_no')->map(fn ($w) => (int) $w)->max();
    $bestWeekData = ConsolidatedUpload::where('crop_year', $currentCropYear)
        ->select('week_no', DB::raw('SUM(CAST(ta_wt AS DECIMAL(12,3))) as total_ta_wt'))
        ->groupBy('week_no')
        ->orderByDesc('total_ta_wt')
        ->first();

    $bestWeek = $bestWeekData ? (int) $bestWeekData->week_no : 0;
    $bestWeekCane = $bestWeekData ? (float) $bestWeekData->total_ta_wt : 0;
    
    $quedanPriceQuery = QuedanPrice::orderBy('created_at', 'desc');
    $molassesPriceQuery = MolassesPrice::orderBy('created_at', 'desc');
    $quedanPriceQuery->where('crop_year', $currentCropYear);
    $molassesPriceQuery->where('crop_year', $currentCropYear);
    if ($filterWeekNo) {
        $quedanPriceQuery->where('week_no', $filterWeekNo);
        $molassesPriceQuery->where('week_no', $filterWeekNo);
    }
    
    $latestQuedan = $quedanPriceQuery->first();
    $latestMolasses = $molassesPriceQuery->first();
    
    $quedanPrice = $latestQuedan ? (float) $latestQuedan->quedan_price : 0;
    $quedanType = $latestQuedan ? $latestQuedan->quedan_type : 'N/A';
    $quedanTime = $latestQuedan ? $latestQuedan->created_at->diffForHumans() : 'No data';
    $molassesPrice = $latestMolasses ? (float) $latestMolasses->mol_price : 0;
    $molassesTime = $latestMolasses ? $latestMolasses->created_at->diffForHumans() : 'No data';
    
    $yearlyLabels = [];
    $yearlyData = [];
    foreach ($allCropYears as $cropYear) {
        $yearlyLabels[] = $cropYear;
        $yQuery = ConsolidatedUpload::where('crop_year', $cropYear);
        if ($filterWeekNo) $yQuery->where('week_no', $filterWeekNo);
        $yearlyData[] = (float) $yQuery->sum(DB::raw('CAST(ta_wt AS DECIMAL(12,3))'));
    }
    
    $weeklyData = $this->getWeeklyData($currentCropYear, $filterWeekNo);
    $topPlanters = $this->getTopPlanters($currentCropYear, $filterWeekNo);
    $recentPrices = $this->getRecentPrices($currentCropYear, $filterWeekNo);
    $alerts = $this->getAlerts($currentCropYear, $totalTAWT, $totalSummary, $activePlantersCount, $filterWeekNo);
    $riskPlanters = $this->getRiskPlanters($currentCropYear, $filterWeekNo);
    $loanStats = $this->getLoanStatsOverview();
    
    $activities = $this->getActivities($currentCropYear, $filterWeekNo, $quedanPrice, $quedanType, 
        $molassesPrice, $activePlantersCount, $totalPlanters, $maxWeek, $quedanTime, $molassesTime);
    
    return response()->json([
        'stats' => [
            'totalNetCane' => (float) $totalTAWT,
            'totalNetAmount' => (float) $totalSummary,
            'activePlanters' => $activePlantersCount,
            'totalPlanters' => $totalPlanters,
            'currentCropYear' => $currentCropYear,
            'currentWeek' => $filterWeekNo ? (int) $filterWeekNo : 0,
            'bestWeek' => $bestWeek,
            'bestWeekCane' => $bestWeekCane,
            'caneChange' => round($caneChange, 1),
            'amountChange' => 12.5,
            'quedanPrice' => $quedanPrice,
            'quedanType' => $quedanType,
            'molassesPrice' => $molassesPrice,
            'activeLoans' => \App\Models\Loan::where('status', 'active')->count(),
            'totalLoanAmount' => \App\Models\Loan::whereIn('status', ['active', 'approved'])->sum('principal_amount'),
            'totalMolasses' => 0,
            'averageYield' => $activePlantersCount > 0 ? round($totalTAWT / $activePlantersCount, 2) : 0,
            // 'bestWeek' => (int) $maxWeek,
            // 'bestWeekCane' => (float) ConsolidatedUpload::where('crop_year', $currentCropYear)->where('week_no', $maxWeek)->sum('ta_wt'),
            'collectionRate' => $this->getLoanCollectionRate(),
            'riskPlanters' => count($riskPlanters),
            'pendingApprovals' => \App\Models\Loan::where('status', 'pending')->count(),
        ],
        'yearlyData' => ['labels' => $yearlyLabels, 'datasets' => [['data' => $yearlyData]]],
        'weeklyData' => $weeklyData,
        'monthlyData' => $this->getMonthlyAverageData($currentCropYear, $filterWeekNo),
        'activities' => $activities,
        'topPlanters' => $topPlanters,
        'recentPrices' => $recentPrices,
        'availableYears' => $allCropYears->values(),
        'alerts' => $alerts,
        'recommendations' => $this->getRecommendations($currentCropYear, $totalTAWT, $maxWeek),
        'riskPlanters' => $riskPlanters,
        'loanStats' => $loanStats,
        'distributionData' => $this->getDistributionData($currentCropYear, $filterWeekNo),
    ]);
}

private function getWeeklyData($cropYear, $weekNo = null)
{
    $query = ConsolidatedUpload::where('crop_year', $cropYear);
    if ($weekNo) $query->where('week_no', $weekNo);
    $weeks = $query
        ->select('week_no', DB::raw('SUM(CAST(ta_wt AS DECIMAL(12,3))) as total_cane'))
        ->groupBy('week_no')
        ->orderByRaw('CAST(week_no AS UNSIGNED) ASC')
        ->limit(52)
        ->get();

    $labels = [];
    $data = [];
    foreach ($weeks as $item) {
        $labels[] = 'Week ' . $item->week_no;
        $data[] = (float) $item->total_cane;
    }

    return ['labels' => $labels, 'datasets' => [['data' => $data]]];
}

private function getTopPlanters($cropYear, $weekNo = null)
{
    $query = ConsolidatedUpload::where('crop_year', $cropYear)
        ->select(
            'planter_code',
            'planter_name',
            DB::raw('SUM(CAST(ta_wt AS DECIMAL(12,3))) as total_cane'),
            DB::raw('SUM(CAST(total_summary AS DECIMAL(12,2))) as total_amount')
        )
        ->groupBy('planter_code', 'planter_name')
        ->orderByDesc('total_amount');
    
    if ($weekNo) $query->where('week_no', $weekNo);

    return $query->limit(10)->get()->map(function($p) {
        return [
            'planter_code' => $p->planter_code,
            'planter_name' => $p->planter_name,
            'total_cane' => (float) $p->total_cane,
            'total_amount' => (float) $p->total_amount,
        ];
    })->values()->toArray();
}

private function getRiskPlanters($cropYear, $weekNo = null)
{
    $query = ConsolidatedUpload::where('crop_year', $cropYear);
    if ($weekNo) $query->where('week_no', $weekNo);
    return $query
        ->select('planter_code', 'planter_name', DB::raw('SUM(CAST(ta_wt AS DECIMAL(12,3))) as total_cane'))
        ->groupBy('planter_code', 'planter_name')
        ->having('total_cane', '<', 5)
        ->orderBy('total_cane')
        ->limit(10)
        ->get()
        ->map(function($p) {
            return [
                'planter_code' => $p->planter_code,
                'planter_name' => $p->planter_name,
                'total_cane' => (float) $p->total_cane,
            ];
        })
        ->values()
        ->toArray();
}

private function getDistributionData($cropYear, $weekNo = null)
{
    $query = ConsolidatedUpload::where('crop_year', $cropYear);
    if ($weekNo) $query->where('week_no', $weekNo);
    
    $grandTotal = (clone $query)->sum(DB::raw('CAST(ta_wt AS DECIMAL(12,3))'));
    
    if ($grandTotal <= 0) {
        return [
            'labels' => ['No Data'],
            'datasets' => [['data' => [1], 'backgroundColor' => ['#e5e7eb']]]
        ];
    }
    
    $top5 = (clone $query)
        ->select('planter_name', DB::raw('SUM(CAST(ta_wt AS DECIMAL(12,3))) as total_cane'))
        ->groupBy('planter_name')
        ->orderByDesc('total_cane')
        ->limit(5)
        ->get();
    
    $top5Total = $top5->sum('total_cane');
    $othersTotal = $grandTotal - $top5Total;
    
    $labels = [];
    $data = [];
    $colors = ['#22c55e', '#3b82f6', '#a855f7', '#f59e0b', '#ef4444', '#94a3b8'];
    
    foreach ($top5 as $t) {
        $labels[] = $t->planter_name;
        $data[] = (float) $t->total_cane;
    }
    
    if ($othersTotal > 0) {
        $labels[] = 'Other Planters';
        $data[] = (float) $othersTotal;
    }
    
    return [
        'labels' => $labels,
        'datasets' => [['data' => $data, 'backgroundColor' => array_slice($colors, 0, count($labels))]]
    ];
}

private function getAlerts($cropYear, $totalCane, $totalAmount, $activePlanters, $weekNo = null)
{
    $alerts = [];
    
    if ($totalCane == 0) {
        $alerts[] = ['type' => 'warning', 'title' => 'No Production Data', 'message' => 'No production records found for ' . $cropYear . '. Upload weekly summaries.'];
    }
    
    $pendingLoans = \App\Models\Loan::where('status', 'pending')->count();
    if ($pendingLoans > 0) {
        $alerts[] = ['type' => 'info', 'title' => 'Pending Loan Approvals', 'message' => $pendingLoans . ' loan application(s) awaiting approval.'];
    }
    
    $overduePayments = \App\Models\LoanAmortization::where('status', 'overdue')->count();
    if ($overduePayments > 0) {
        $alerts[] = ['type' => 'danger', 'title' => 'Overdue Loan Payments', 'message' => $overduePayments . ' overdue amortization(s) require attention.'];
    }
    
    $quedanPriceQuery = QuedanPrice::where('crop_year', $cropYear);
    if ($weekNo) $quedanPriceQuery->where('week_no', $weekNo);
    if (!$quedanPriceQuery->exists()) {
        $alerts[] = ['type' => 'warning', 'title' => 'Quedan Price Not Set', 'message' => 'No quedan price configured for ' . $cropYear . '.'];
    }
    
    return $alerts;
}

private function getRecommendations($cropYear, $totalCane, $maxWeek)
{
    $recommendations = [];
    
    if ($totalCane == 0) {
        $recommendations[] = ['icon' => 'fas fa-upload', 'message' => 'Upload weekly summary data to start tracking production metrics.'];
    }
    
    if ($maxWeek > 0 && $maxWeek < 22) {
        $recommendations[] = ['icon' => 'fas fa-calendar-check', 'message' => 'You are in Week ' . $maxWeek . '. Keep uploads current for accurate reporting.'];
    }
    
    $inactivePlanters = \App\Models\PlanterProfile::where('status', '!=', 'active')->count();
    if ($inactivePlanters > 0) {
        $recommendations[] = ['icon' => 'fas fa-user-check', 'message' => $inactivePlanters . ' inactive planters. Review and update their status.'];
    }
    
    $recommendations[] = ['icon' => 'fas fa-chart-line', 'message' => 'Compare production with previous crop year to identify trends.'];
    
    return $recommendations;
}

private function getLoanStatsOverview()
{
    $activeLoans = \App\Models\Loan::where('status', 'active')->get();
    
    return [
        'active_count' => $activeLoans->count(),
        'total_principal' => $activeLoans->sum('principal_amount'),
        'total_balance' => $activeLoans->sum('balance'),
        'collection_rate' => $this->getLoanCollectionRate(),
    ];
}

private function getLoanCollectionRate()
{
    $totalDue = \App\Models\LoanAmortization::whereHas('loan', function($q) {
        $q->where('status', 'active');
    })->sum('amount_due');
    
    $totalPaid = \App\Models\LoanAmortization::whereHas('loan', function($q) {
        $q->where('status', 'active');
    })->whereIn('status', ['paid', 'partial'])->sum('amount_paid');
    
    return $totalDue > 0 ? round(($totalPaid / $totalDue) * 100, 1) : 0;
}

/**
 * Net cane per month of the crop season (September to August), from the Trucking Summary Report
 * (trucking_allowance.net_cane). Each week goes to the month its middle day falls in, from the
 * Week No setup; a week without dates is placed from 1 September of the crop year.
 */
private function getMonthlyAverageData($cropYear, $weekNo = null)
{
    $startYear = preg_match('/^(\d{4})/', (string) $cropYear, $m) ? (int) $m[1] : (int) date('Y');
    // Crop season months, September to August
    $monthKeys = [];
    for ($i = 0; $i < 12; $i++) {
        $monthKeys[] = date('Y-m', mktime(0, 0, 0, 9 + $i, 1, $startYear));
    }
    $totals = array_fill_keys($monthKeys, 0.0);

    // Month of each week, from its start and end dates
    $weekMonth = [];
    foreach (\App\Models\WeekNo::where('crop_year', $cropYear)->whereNotNull('week_start_date')->get(['week_no', 'week_start_date', 'week_end_date']) as $w) {
        $startTs = strtotime((string) $w->week_start_date);
        $endTs = $w->week_end_date ? strtotime((string) $w->week_end_date) : $startTs + 6 * 86400;
        $weekMonth[(int) $w->week_no] = date('Y-m', (int) (($startTs + $endTs) / 2));
    }

    $query = \App\Models\TruckingAllowance::where('crop_year', $cropYear);
    if ($weekNo) {
        $query->whereIn('week_no', [(string) (int) $weekNo, str_pad((string) (int) $weekNo, 2, '0', STR_PAD_LEFT)]);
    }
    $weeklyData = $query->selectRaw('week_no, SUM(net_cane) as total_net_cane')->groupBy('week_no')->get();

    foreach ($weeklyData as $week) {
        $w = (int) $week->week_no;
        $month = $weekMonth[$w] ?? date('Y-m', mktime(0, 0, 0, 9, 1 + ($w - 1) * 7 + 3, $startYear));
        if (array_key_exists($month, $totals)) {
            $totals[$month] += (float) $week->total_net_cane;
        }
    }

    return [
        'labels' => array_map(fn ($k) => date('M Y', strtotime($k . '-01')), $monthKeys),
        'datasets' => [['data' => array_map(fn ($t) => round($t, 3), array_values($totals))]],
    ];
}
private function getActivities($cropYear, $weekNo, $quedanPrice, $quedanType, $molassesPrice, $activePlanters, $totalPlanters, $maxWeek, $quedanTime, $molassesTime)
{
    $weekLabel = $weekNo ? "Week {$weekNo}" : ($maxWeek > 0 ? "Week {$maxWeek}" : 'N/A');
    
    // Check if there's actual production data for this crop year
    $hasProductionData = $activePlanters > 0;
    
    return [
        [
            'id' => 1,
            'description' => $quedanPrice > 0 
                ? 'Quedan price: ₱' . number_format($quedanPrice, 2) . ' (Type: ' . $quedanType . ')'
                : 'No quedan price set for ' . $cropYear,
            'time' => $quedanTime,
            'icon' => 'fas fa-tag',
            'bgColor' => 'bg-green-100',
            'iconColor' => 'text-green-600'
        ],
        [
            'id' => 2,
            'description' => $hasProductionData 
                ? 'Current: Crop Year ' . $cropYear . ' - ' . $weekLabel
                : 'No production data for Crop Year ' . $cropYear,
            'time' => $hasProductionData ? 'Current season' : 'No data',
            'icon' => 'fas fa-calendar-week',
            'bgColor' => $hasProductionData ? 'bg-blue-100' : 'bg-gray-100',
            'iconColor' => $hasProductionData ? 'text-blue-600' : 'text-gray-400'
        ],
        [
            'id' => 3,
            'description' => $hasProductionData 
                ? $activePlanters . ' active planters in ' . $cropYear . ' (' . $totalPlanters . ' total)'
                : 'No planters in ' . $cropYear,
            'time' => $hasProductionData ? 'Current season' : 'No data',
            'icon' => 'fas fa-users',
            'bgColor' => $hasProductionData ? 'bg-purple-100' : 'bg-gray-100',
            'iconColor' => $hasProductionData ? 'text-purple-600' : 'text-gray-400'
        ],
        [
            'id' => 4,
            'description' => $molassesPrice > 0 
                ? 'Molasses price: ₱' . number_format($molassesPrice, 2)
                : 'No molasses price set for ' . $cropYear,
            'time' => $molassesTime,
            'icon' => 'fas fa-flask',
            'bgColor' => 'bg-orange-100',
            'iconColor' => 'text-orange-600'
        ]
    ];
}

private function getRecentPrices($cropYear = null, $weekNo = null)
{
    $quedanQuery = QuedanPrice::orderBy('created_at', 'desc');
    $molassesQuery = MolassesPrice::orderBy('created_at', 'desc');
    
    if ($cropYear) {
        $quedanQuery->where('crop_year', $cropYear);
        $molassesQuery->where('crop_year', $cropYear);
    }
    if ($weekNo) {
        $quedanQuery->where('week_no', $weekNo);
        $molassesQuery->where('week_no', $weekNo);
    }
    
    $quedanPrices = $quedanQuery->limit(5)->get();
    $molassesPrices = $molassesQuery->limit(5)->get();
    
    $prices = [];
    
    foreach ($quedanPrices as $item) {
        $prices[] = [
            'id' => 'q_' . $item->id,
            'date' => $item->created_at->format('M d, Y'),
            'type' => 'Quedan',
            'crop_year' => $item->crop_year,
            'week_no' => $item->week_no,
            'price' => (float) $item->quedan_price
        ];
    }
    
    foreach ($molassesPrices as $item) {
        $prices[] = [
            'id' => 'm_' . $item->id,
            'date' => $item->created_at->format('M d, Y'),
            'type' => 'Molasses',
            'crop_year' => $item->crop_year,
            'week_no' => $item->week_no,
            'price' => (float) $item->mol_price
        ];
    }
    
    usort($prices, function($a, $b) {
        return strtotime($b['date']) - strtotime($a['date']);
    });
    
    return array_slice($prices, 0, 8);
}

    public function dashboardWeekly(Request $request)
    {
        $year = $request->get('year', '20242025');
        $weeklyData = $this->getWeeklyData($year);
        return response()->json($weeklyData);
    }
}
