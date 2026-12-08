<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\TruckingAllowance;
use App\Models\AuditLog;
use App\Models\ConsolidatedUpload;
use App\Services\PlanterProfileSync;
use App\Support\LedgerPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

class TruckingAllowanceController extends Controller
{
    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 50);
        
        $query = TruckingAllowance::orderBy('planter_name');
        $this->applyPeriod($query, $request);

        if ($request->search) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('planter_name', 'like', "%{$search}%")
                  ->orWhere('planter_code', 'like', "%{$search}%")
                  ->orWhere('trans_code', 'like', "%{$search}%");
            });
        }

        $sortField = $request->get('sort_field', 'planter_name');
        $sortDirection = $request->get('sort_direction', 'asc');
        $allowedFields = ['planter_code', 'planter_name', 'crop_year', 'week_no', 'net_cane', 'ta_amount', 'trans_code'];
        
        if (in_array($sortField, $allowedFields)) {
            $query->orderBy($sortField, $sortDirection === 'asc' ? 'asc' : 'desc');
        }
        
        $uploads = $query->paginate($perPage);
        
        $totals = [
            'total_records' => TruckingAllowance::count(),
            'total_net_cane' => TruckingAllowance::sum('net_cane'),
            'total_ta_amount' => TruckingAllowance::sum('ta_amount'),
        ];
        
        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'data' => $uploads->items(),
                'current_page' => $uploads->currentPage(),
                'last_page' => $uploads->lastPage(),
                'total' => $uploads->total(),
                'per_page' => $uploads->perPage(),
                'missing' => $request->crop_year ? $this->missingPlanters($request) : null,
            ]);
        }
        
        return view('reports.trucking-allowance', compact('uploads', 'totals'));
    }

    /**
     * Planters with trucking allowance tons (Trucking Allowance Report) but no Trucking Summary row in the same
     * week: rows skipped by the upload. Their net tons are left out of the vouchers' 7.00/net ton service charge.
     */
    private function missingPlanters(Request $request): ?array
    {
        $key = fn ($row) => (int) $row->week_no . '|' . PlanterProfileSync::key($row->planter_code);

        $here = TruckingAllowance::query();
        $this->applyPeriod($here, $request);
        $here = $here->get(['week_no', 'planter_code']);
        // Weeks not uploaded here at all are not "skipped rows"
        $weeks = $here->map(fn ($row) => (int) $row->week_no)->flip();
        $have = $here->map($key)->flip();

        $report = ConsolidatedUpload::query()->where('ta_wt', '>', 0);
        $this->applyPeriod($report, $request);
        $missing = $report->orderBy('planter_name')->get(['week_no', 'planter_code', 'planter_name', 'ta_wt'])
            ->filter(fn ($row) => $weeks->has((int) $row->week_no) && !$have->has($key($row)));

        return $missing->isEmpty() ? null : [
            'count' => $missing->count(),
            'tons' => round($missing->sum(fn ($row) => (float) $row->ta_wt), 3),
            'weeks' => $missing->map(fn ($row) => (int) $row->week_no)->unique()->sort()->implode(', '),
            'names' => $missing->map(fn ($row) => trim($row->planter_name))->unique()->take(40)->implode(' · '),
        ];
    }

    public function getFilters()
    {
        $cropYears = TruckingAllowance::select('crop_year')->distinct()->orderBy('crop_year')->pluck('crop_year');
        
        $weeksData = TruckingAllowance::select('crop_year', 'week_no', DB::raw('COUNT(*) as count'))
            ->groupBy('crop_year', 'week_no')
            ->orderBy('crop_year')
            ->orderBy('week_no')
            ->get()
            ->map(function($item) {
                return [
                    'crop_year' => $item->crop_year,
                    'week_no' => $item->week_no,
                    'count' => $item->count
                ];
            });
        
        return response()->json([
            'crop_years' => $cropYears,
            'weeks_data' => $weeksData
        ]);
    }

    /**
     * Crop year and week range filter; weeks only apply within one crop year
     */
    private function applyPeriod($query, Request $request): void
    {
        if (!$request->filled('crop_year')) {
            return;
        }

        $query->where('crop_year', $request->crop_year);

        if ($request->filled('week_from') && $request->filled('week_to')) {
            $from = (int) $request->week_from;
            $to = (int) $request->week_to;
            $query->whereRaw('CAST(week_no AS UNSIGNED) BETWEEN ? AND ?', [min($from, $to), max($from, $to)]);
        }
    }

    public function exportPDF(Request $request)
    {
        $query = TruckingAllowance::orderBy('planter_name');
        $this->applyPeriod($query, $request);

        if ($request->search) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('planter_name', 'like', "%{$search}%")
                  ->orWhere('planter_code', 'like', "%{$search}%");
            });
        }
        
        // Every matching row (no 500-row cap); large lists print in parts
        $uploads = $query->get();
        $preview = $request->boolean('preview');

        return LedgerPdf::response($request, $uploads, 'Trucking Summary Report', [
            ['key' => 'crop_year', 'label' => 'Season'],
            ['key' => 'week_no', 'label' => 'Week'],
            ['key' => 'planter_code', 'label' => 'Planter Code'],
            ['key' => 'planter_name', 'label' => 'Planter Name'],
            ['key' => 'trans_code', 'label' => 'Transport Code'],
            ['key' => 'net_cane', 'label' => 'Net Cane (t)', 'decimals' => 3],
            ['key' => 'ta_amount', 'label' => 'TA Amount (PHP)', 'decimals' => 2],
        ], 'trucking-allowance-report', function ($parts) use ($request, $uploads, $preview) {
            AuditLog::log($preview ? 'preview' : 'export', 'reports', $preview ? 'Previewed trucking allowance report PDF' : 'Exported trucking allowance report PDF', [
                'records' => $uploads->count(),
                'crop_year' => $request->crop_year ?: 'all',
                'weeks' => $request->filled('week_from') ? $request->week_from . ' - ' . $request->week_to : 'all',
                'part' => $parts->label() ?: 'whole',
            ]);
        });
    }

    public function deleteAll()
    {
        $count = TruckingAllowance::count();
        
        if ($count === 0) {
            return response()->json(['message' => 'No records to delete'], 400);
        }
        
        TruckingAllowance::truncate();
        
        AuditLog::log('delete', 'trucking_allowance', "Deleted ALL trucking allowance records ({$count} records)", [
            'deleted_count' => $count,
            'deleted_by' => auth()->user()->username ?? 'System'
        ]);
        
        return response()->json([
            'message' => "Successfully deleted {$count} trucking allowance records",
            'count' => $count
        ]);
    }

    public function deleteByWeek(Request $request)
    {
        $request->validate([
            'crop_year' => 'required|string',
            'week_no' => 'required|string'
        ]);
        
        $count = TruckingAllowance::where('crop_year', $request->crop_year)
            ->where('week_no', $request->week_no)
            ->count();
        
        if ($count === 0) {
            return response()->json(['message' => 'No records found for the specified crop year and week'], 400);
        }
        
        TruckingAllowance::where('crop_year', $request->crop_year)
            ->where('week_no', $request->week_no)
            ->delete();
        
        AuditLog::log('delete', 'trucking_allowance', "Deleted trucking allowance records for {$request->crop_year} Week {$request->week_no} ({$count} records)", [
            'crop_year' => $request->crop_year,
            'week_no' => $request->week_no,
            'deleted_count' => $count,
            'deleted_by' => auth()->user()->username ?? 'System'
        ]);
        
        return response()->json([
            'message' => "Successfully deleted {$count} records for {$request->crop_year} Week {$request->week_no}",
            'count' => $count
        ]);
    }

    public function deleteSelected(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'required|integer|exists:trucking_allowance,id'
        ]);
        
        $count = count($request->ids);
        $records = TruckingAllowance::whereIn('id', $request->ids)->get();
        
        TruckingAllowance::whereIn('id', $request->ids)->delete();
        
        AuditLog::log('delete', 'trucking_allowance', "Deleted {$count} selected trucking allowance records", [
            'deleted_ids' => $request->ids,
            'deleted_count' => $count,
            'sample_records' => $records->take(3)->map(function($r) {
                return [
                    'planter_code' => $r->planter_code,
                    'planter_name' => $r->planter_name,
                    'crop_year' => $r->crop_year,
                    'week_no' => $r->week_no
                ];
            })->toArray(),
            'deleted_by' => auth()->user()->username ?? 'System'
        ]);
        
        return response()->json([
            'message' => "Successfully deleted {$count} selected records",
            'count' => $count
        ]);
    }
}
