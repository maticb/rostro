# AccountController review

**AI-generated suggested fixes based on Matic’s own [review comments on PR #2](https://github.com/maticb/rostro/pull/2).** The linked questions and observations are Matic’s. The severity ratings, impact assessment and proposed implementation are AI suggestions based only on the supplied diff and comments.

## Findings

Line numbers refer to [the appendix controller as reviewed](https://github.com/maticb/rostro/blob/dfd82b36c8c01976140365f1f8c7e2f2b202e019/docs/appendix-a4/AccountController.php). Severity assumes these methods handle live requests. The diff shows a documentation example and does not establish what is deployed.

| Line | Matic’s observation | Severity | Potential impact and suggested fix |
| --- | --- | --- | --- |
| [12](https://github.com/maticb/rostro/pull/2#discussion_r4947289180) | Where is account access checked? | Critical if absent | A caller could target another account for edits, statements or withdrawals. Verify authentication and enforce a policy for each action. Use `findOrFail` so missing accounts return 404. |
| [13](https://github.com/maticb/rostro/pull/2#discussion_r4947308211) | All request fields reach the update. | High | Depending on model guards, callers could alter protected fields such as balance. Validate and pass only explicitly editable fields. |
| [14](https://github.com/maticb/rostro/pull/2#discussion_r4947298462) | Consider an API resource. | Medium | Serializing the model can expose internal fields as the model changes. Return a resource listing public fields. |
| [18](https://github.com/maticb/rostro/pull/2#discussion_r4947312558) | SQL injection in the statement query. | Critical | Both inputs can change the SQL and bypass account filtering. Use bound query-builder conditions with the authorized account ID and a validated date. |
| [19](https://github.com/maticb/rostro/pull/2#discussion_r4947338302) | Limit the date range or paginate results. | High | Large statements can exhaust memory. Cap the lookback and page selected columns in a stable order. Keep the total for the whole range. |
| [22](https://github.com/maticb/rostro/pull/2#discussion_r4947345727) | One account query per position. | Medium | Database calls grow with statement size. Load the single account once before querying positions. |
| [23](https://github.com/maticb/rostro/pull/2#discussion_r4947375329) | Is `fx_rate` available? | High | A missing or inappropriate rate can invalidate the total. Confirm the currency, rate source, effective time and rounding rule. Fail explicitly when required rates are unavailable. |
| [25](https://github.com/maticb/rostro/pull/2#discussion_r4947380817) | The entire request is logged. | High | Arbitrary sensitive fields could persist in logs. Record only approved metadata such as page size. |
| [31](https://github.com/maticb/rostro/pull/2#discussion_r4947389481) | Negative amounts pass the balance check. | Critical | Subtracting a negative amount increases the balance if execution reaches the debit. Reject zero, negative and malformed values before any side effect. |
| [32–34](https://github.com/maticb/rostro/pull/2#discussion_r4947410129) | Coordinate the payout and balance change. | Critical | Concurrent withdrawals can spend the same funds. Lock the account, recheck funds and atomically reserve the amount with a pending withdrawal record. |
| [32](https://github.com/maticb/rostro/pull/2#discussion_r4947436560) | External payouts need idempotency. | Critical | A provider may pay even when a local transaction fails or a response times out. Deduplicate client retries and use the persisted withdrawal ID as the provider retry key. |
| [36](https://github.com/maticb/rostro/pull/2#discussion_r4947423104) | Insufficient funds still return success. | High | Clients can report a payout that never happened. Return a clear error for insufficient funds and distinguish accepted requests from completed payouts. |

## Assumptions and proposed contracts

- Assume authenticated routes, action policies and an `AccountResource` exposing only approved fields. `display_name` illustrates an editable field. Confirm it against the model and API before use.
- The example uses integer account IDs, unique position IDs, UTC timestamps, a two-year lookback and 100 rows per page. The proposed `StatementTotals` interface aggregates the full filtered query without loading every row. It needs agreed currency, FX and rounding rules, including how to report unavailable rates.
- The example accepts a positive decimal **string** and a UUID idempotency key. The PR leaves monetary units and storage unspecified. The proposed `Withdrawals::reserveOnce` implementation must validate currency precision and limits, convert exactly to the chosen storage format and reject invalid amounts with a validation error. Avoid floating-point arithmetic.
- Under the account lock, `reserveOnce` checks for a prior request before checking funds. Enforce uniqueness on account, actor and key. Return the original ID and status on a matching retry. Throw `IdempotencyConflict` for a changed amount or `InsufficientFunds` for a new request that exceeds available funds. Reserve funds and persist a pending withdrawal on the same database connection and transaction.
- After commit, a worker claims the pending record and uses its ID as a stable payout key. Record settlement or release the reservation once on confirmed failure. Reconcile uncertain outcomes before retrying if the provider cannot deduplicate. A database rollback cannot undo a remote payout.

## Corrected example code

This Laravel controller illustrates the proposed contracts. The PR does not supply their implementations, the policies, the resource, the exception classes or the worker.

```php
<?php

namespace App\Http\Controllers;

use App\Contracts\StatementTotals;
use App\Contracts\Withdrawals;
use App\Exceptions\IdempotencyConflict;
use App\Exceptions\InsufficientFunds;
use App\Http\Resources\AccountResource;
use App\Models\TradingAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class AccountController extends Controller
{
    public function update(Request $request, $id)
    {
        $account = TradingAccount::findOrFail($id);
        Gate::authorize('update', $account);
        $fields = $request->validate([
            'display_name' => ['required', 'string', 'max:100'],
        ]);
        $account->update($fields);

        return new AccountResource($account);
    }

    public function statement(Request $request, StatementTotals $totals)
    {
        $now = now('UTC');
        $input = $request->validate([
            'account_id' => ['required', 'integer'],
            'from' => [
                'required', 'date_format:Y-m-d',
                'after_or_equal:' . $now->copy()->subYearsNoOverflow(2)->toDateString(),
                'before_or_equal:' . $now->toDateString(),
            ],
        ]);
        $account = TradingAccount::findOrFail($input['account_id']);
        Gate::authorize('statement', $account);

        $positions = DB::table('positions')
            ->where('account_id', $account->getKey())
            ->whereBetween('closed_at', [$input['from'], $now]);
        $total = $totals->forWindow($account, clone $positions);
        $page = $positions->orderBy('closed_at')->orderBy('id')
            ->cursorPaginate(100, ['id', 'closed_at', 'profit']);

        Log::info('Statement generated', ['page_size' => $page->count()]);

        return response()->json([
            'rows' => $page->items(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'total' => $total,
        ]);
    }

    public function withdraw(Request $request, Withdrawals $withdrawals, $id)
    {
        $input = validator([
            'amount' => $request->input('amount'),
            'request_key' => $request->header('Idempotency-Key'),
        ], [
            'amount' => [
                'bail', 'required', 'string', 'max:64',
                'regex:/\A(?=.*[1-9])[0-9]+(?:\.[0-9]+)?\z/',
            ],
            'request_key' => ['required', 'uuid'],
        ])->validate();

        $actor = $request->user();
        $connection = (new TradingAccount())->getConnection();
        try {
            $result = $connection->transaction(function () use ($id, $actor, $input, $withdrawals) {
                $account = TradingAccount::query()->lockForUpdate()->findOrFail($id);
                Gate::authorize('withdraw', $account);

                return $withdrawals->reserveOnce(
                    $account,
                    $actor->getAuthIdentifier(),
                    $input['amount'],
                    strtolower($input['request_key'])
                );
            });
        } catch (IdempotencyConflict $e) {
            return response()->json(['error' => 'Key reused for a different amount.'], 409);
        } catch (InsufficientFunds $e) {
            return response()->json(['error' => 'Insufficient funds.'], 422);
        }

        return response()->json([
            'id' => $result->id,
            'status' => $result->status,
        ], $result->status === 'pending' ? 202 : 200);
    }
}
```
