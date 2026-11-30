<?php

namespace App\Services\Payroll;

use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Location;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;

/**
 * Journal entries for payroll v2. Accounts (salary expense, salaries payable, employee advances)
 * are created on first use when missing. Every entry is balanced and posted.
 */
class PayrollGlService
{
    public function account(string $key): LedgerAccount
    {
        $def = config("payroll_v2.accounts.$key");
        if (! is_array($def)) {
            throw new \InvalidArgumentException("Unknown payroll account {$key}.");
        }

        return LedgerAccount::query()->firstOrCreate(
            ['code' => $def['code']],
            ['name' => $def['name'], 'type' => $def['type'], 'is_system' => true, 'is_active' => true],
        );
    }

    public function walletAccountId(Wallet $wallet): int
    {
        if (! $wallet->is_active || ! $wallet->ledger_account_id) {
            throw new PayrollException('WALLET_INVALID', 'The wallet is inactive or has no ledger account.');
        }

        return (int) $wallet->ledger_account_id;
    }

    /** Branch used when an employee has none (the lowest-id branch, else any location). */
    public function fallbackBranchId(): int
    {
        $id = Location::query()->where('type', 'branch')->orderBy('id')->value('id')
            ?? Location::query()->orderBy('id')->value('id');
        if ($id === null) {
            throw new PayrollException('NO_BRANCH', 'No branch exists to post the journal entry to.');
        }

        return (int) $id;
    }

    /**
     * @param  list<array{ledger_account_id: int, debit: float, credit: float, line_memo?: string|null}>  $lines
     */
    public function post(int $branchId, string $date, string $description, string $source, array $lines, ?int $userId,
        string $referenceType, int $referenceId): JournalEntry
    {
        $lines = array_values(array_filter($lines, fn ($l) => round((float) $l['debit'], 2) > 0 || round((float) $l['credit'], 2) > 0));
        $dr = round(array_sum(array_map(fn ($l) => round((float) $l['debit'], 2), $lines)), 2);
        $cr = round(array_sum(array_map(fn ($l) => round((float) $l['credit'], 2), $lines)), 2);
        if (count($lines) < 2 || abs($dr - $cr) > 0.001) {
            throw new \InvalidArgumentException('Payroll journal entry is not balanced.');
        }

        return DB::transaction(function () use ($branchId, $date, $description, $source, $lines, $userId, $referenceType, $referenceId): JournalEntry {
            $entry = JournalEntry::create([
                'branch_id' => $branchId,
                'entry_date' => $date,
                'description' => $description,
                'source' => $source,
                'status' => 'posted',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'created_by' => $userId,
            ]);
            $entry->document_no = 'JE-'.$date.'-'.$entry->id;
            $entry->save();
            foreach ($lines as $l) {
                JournalLine::create([
                    'journal_entry_id' => $entry->id,
                    'ledger_account_id' => (int) $l['ledger_account_id'],
                    'debit' => round((float) $l['debit'], 2),
                    'credit' => round((float) $l['credit'], 2),
                    'line_memo' => $l['line_memo'] ?? null,
                ]);
            }

            return $entry;
        });
    }
}
