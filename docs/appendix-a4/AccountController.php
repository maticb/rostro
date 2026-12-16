<?php
namespace App\Http\Controllers;

use App\Models\TradingAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
class AccountController extends Controller
{
    public function update(Request $request, $id)
    {
        $account = TradingAccount::find($id);
        $account->update($request->all());
        return $account;
    }
    public function statement(Request $request)
    {
        $rows = DB::select("SELECT * FROM positions WHERE account_id = " . $request->account_id
            . " AND closed_at >= '" . $request->from . "'");
        $total = 0;
        foreach ($rows as $row) {
            $account = TradingAccount::find($row->account_id);
            $total += $row->profit * $account->fx_rate;
        }
        Log::info('Statement generated', $request->all());
        return response()->json(['rows' => $rows, 'total' => $total]);
    }
    public function withdraw(Request $request, $id)
    {
        $account = TradingAccount::find($id);
        if ($account->balance >= $request->amount) {
            $this->paymentProvider->payout($account, $request->amount);
            $account->balance = $account->balance - $request->amount;
            $account->save();
        }
        return ['ok' => true];
    }
}
