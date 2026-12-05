<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\CashAdvance;
use App\Models\User;
use App\Models\AuditLog;
use App\Models\LoanSetting;
use App\Services\CashAdvanceSchedule;
use App\Support\AmountInWords;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * CA Receipt, used from Cash Advances > All Cash Advances: prints the "Cash Advance Receipt
 * and Sugar Assignment" with its Cash / Check Voucher, and records the CV No., Check No. and
 * the weeks the advance is deducted (used by the Check Voucher's Cash Advance Payment).
 */
class CaReceiptController extends Controller
{
    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    private function canView(): bool
    {
        if (in_array($this->user()->role, ['Administrator', 'super_admin', 'manager', 'loan_officer'])) {
            return true;
        }
        return $this->user()->hasPermission('view-cash-advances');
    }

    /**
     * Who may edit CV / Check No. and deduction weeks (also used by the All Cash Advances page)
     */
    public static function canManageReceipt(User $user): bool
    {
        if (in_array($user->role, ['Administrator', 'super_admin', 'manager'])) {
            return true;
        }
        return $user->hasAnyPermission(['create-cash-advances', 'process-cash-advance-payments']);
    }

    private function canManage(): bool
    {
        return self::canManageReceipt($this->user());
    }

    /** Receipt signatory slots => Cash Advance Settings key of its default name (null = no default) */
    public const SIGNATORIES = [
        'committee' => 'ca_sig_committee',
        'co_maker' => null,
        'prepared' => 'ca_sig_prepared',
        'approved' => 'ca_sig_approved',
        'received' => null,
    ];

    /** Default signatory names from Cash Advance Settings */
    public static function signatoryDefaults(): array
    {
        $defaults = [];
        foreach (self::SIGNATORIES as $slot => $key) {
            $defaults[$slot] = $key ? (string) LoanSetting::get($key, '') : '';
        }
        return $defaults;
    }

    /** Names printed on the receipt: the cash advance's own, else the settings default */
    public static function signatoriesFor(CashAdvance $ca): array
    {
        $own = $ca->receipt_signatories ?? [];
        $names = [];
        foreach (self::signatoryDefaults() as $slot => $default) {
            $names[$slot] = trim((string) ($own[$slot] ?? '')) ?: $default;
        }
        return $names;
    }

    /**
     * Save the amount, interest, CV No., Check No. and deduction weeks of a cash advance
     */
    public function update(Request $request, CashAdvance $cashAdvance)
    {
        abort_unless($this->canManage(), 403, 'Unauthorized');

        $data = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
            'interest_rate' => 'required|numeric|min:0|max:100',
            'cv_no' => 'nullable|string|max:50',
            'check_no' => 'nullable|string|max:50',
            'deductions' => 'array',
            'deductions.*.week_no' => 'required|string|distinct',
            'deductions.*.amount' => 'required|numeric|min:0.01',
            'signatories' => 'array',
            'signatories.*' => 'nullable|string|max:100',
        ], [
            'deductions.*.week_no.distinct' => 'Each week can only be listed once.',
            'deductions.*.amount.min' => 'Each deduction week needs an amount.',
        ]);

        $deductions = collect($data['deductions'] ?? []);

        // Validate the edited schedule against the new amount and rate, not the ones
        // stored when the receipt dialog opened. Nothing is persisted until the
        // transaction below succeeds.
        $before = $cashAdvance->repayable();
        $amountChange = CashAdvanceSchedule::changeAmount($cashAdvance, $data['amount'] ?? $cashAdvance->amount, $this->user());
        $rate = round((float) $data['interest_rate'], 2);
        // Interest typed in pesos is kept while the amount and rate stay the same
        if ($amountChange || $rate !== round((float) $cashAdvance->interest_rate, 2)) {
            $cashAdvance->interest_rate = $rate;
            $cashAdvance->interest_amount = CashAdvance::flatInterest($cashAdvance->amount, $rate);
        }
        // Weeks that equal the advance + interest + recorded late charges: any other adjustment (a wrong
        // amount typed into the schedule) is gone
        $late = $cashAdvance->lateCharges();
        $expected = round((float) $cashAdvance->amount + (float) $cashAdvance->interest_amount + $late, 2);
        if (round((float) $deductions->sum('amount'), 2) === $expected && round((float) $cashAdvance->adjustment_amount, 2) !== $late) {
            $cashAdvance->adjustment_amount = $late;
            $amountChange ??= 'Deduction weeks corrected to the advance + interest' . ($late > 0 ? ' + late charges' : '');
        }
        CashAdvanceSchedule::validate($cashAdvance, $deductions);

        DB::transaction(function () use ($cashAdvance, $data, $deductions, $amountChange, $before) {
            // Amount, interest and adjustment set above are saved with these
            $cashAdvance->update([
                'interest_rate' => $cashAdvance->interest_rate,
                'interest_amount' => $cashAdvance->interest_amount,
                'cv_no' => $data['cv_no'] ?? null,
                'check_no' => $data['check_no'] ?? null,
                'receipt_signatories' => collect(array_keys(self::SIGNATORIES))
                    ->mapWithKeys(fn ($slot) => [$slot => trim((string) ($data['signatories'][$slot] ?? ''))])
                    ->all(),
            ]);
            CashAdvanceSchedule::apply($cashAdvance, $deductions);
            if ($amountChange) {
                $cashAdvance->adjustments()->create([
                    'type' => 'adjustment',
                    'charge_amount' => round($cashAdvance->repayable() - $before, 2),
                    'repayable_before' => $before,
                    'repayable_after' => $cashAdvance->repayable(),
                    'reason' => $amountChange,
                    'created_by' => auth()->id(),
                ]);
            }
        });

        AuditLog::log('update', 'cash_advances', 'Updated receipt details of cash advance #' . $cashAdvance->ca_number, [
            'interest_rate' => $cashAdvance->interest_rate . '%',
            'interest' => $cashAdvance->interest_amount,
            'cv_no' => $cashAdvance->cv_no,
            'check_no' => $cashAdvance->check_no,
            'deduction_weeks' => $deductions->map(fn ($d) => 'Wk ' . $d['week_no'] . ' = ' . $d['amount'])->implode(', '),
            'signatories' => $cashAdvance->receipt_signatories,
        ] + ($amountChange ? ['amount' => $amountChange] : []));

        $fresh = $cashAdvance->fresh('deductions');

        return response()->json([
            'message' => 'Receipt details saved',
            'cash_advance' => [
                'id' => $fresh->id,
                'amount' => $fresh->amount,
                'status' => $fresh->status,
                'adjustment_amount' => $fresh->adjustment_amount,
                'interest_rate' => $fresh->interest_rate,
                'interest_amount' => $fresh->interest_amount,
                'total_amount' => $fresh->total_amount,
                'balance' => $fresh->balance,
                'cv_no' => $fresh->cv_no,
                'check_no' => $fresh->check_no,
                'receipt_signatories' => $fresh->receipt_signatories,
                'deductions' => $fresh->deductions,
            ],
        ]);
    }

    /**
     * Cash Advance Receipt and Sugar Assignment + Cash / Check Voucher (short bond, portrait)
     */
    public function pdf(Request $request, CashAdvance $cashAdvance)
    {
        abort_unless($this->canView(), 403, 'Unauthorized');

        $cashAdvance->load('deductions', 'planter', 'createdByUser', 'approvedByUser');

        $pdf = Pdf::loadView('pdf.ca-receipt', [
            'ca' => $cashAdvance,
            // Worded like the printed form: "TWENTY THOUSAND Pesos AND 0/100 ONLY"
            'amountInWords' => preg_replace_callback('/ PESOS AND (\d+)\/100/', fn ($m) => ' Pesos AND ' . (int) $m[1] . '/100', AmountInWords::pesos($cashAdvance->amount)),
            'signatories' => self::signatoriesFor($cashAdvance),
            'weeklyInterest' => (float) LoanSetting::get('ca_receipt_weekly_interest', 1),
            'org' => config('kusugpa'),
        ])->setPaper('letter', 'portrait'); // short bond: 8.5" x 11"

        $filename = 'ca-receipt-' . $cashAdvance->ca_number . '.pdf';

        return $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
    }
}
