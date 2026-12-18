<?php

declare(strict_types=1);

namespace FireflyIII;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class History
{
    // Ledger locks the household and writes the receipt before commit. Keep
    // the exact JSON bytes, not Laravel's trimmed/empty-normalized input.
    public static function write(Request $r): JsonResponse
    {
        $raw = $r->getContent();
        abort_unless(DB::transactionLevel() > 0 && $r->isJson() && strlen($raw) <= 1048576, 422);
        $r->validate(['conversations' => 'required|array|min:1', 'conversations.*.turns' => 'required|array|min:1']);
        $household = $r->user()->user_group_id;
        $request = strtolower($r->header('Idempotency-Key'));
        $ciphertext = Crypt::encryptString("$household:$request:".$raw);
        DB::table('conversation_history')->insert([
            'household' => $household, 'request_id' => $request, 'ciphertext' => $ciphertext,
        ]);

        return response()->json(['ok' => true]);
    }

    public static function read(Request $r): JsonResponse
    {
        $household = $r->user()->user_group_id;
        $rows = DB::table('conversation_history as h')
            ->join('ledger_receipts as l', function ($join) {
                $join->on('h.household', '=', 'l.household')->on('h.request_id', '=', 'l.request_id');
            })
            ->where('h.household', $household)->orderBy('h.request_id')
            ->get(['h.request_id', 'h.ciphertext', 'l.revision']);
        $archives = [];
        foreach ($rows as $row) {
            $prefix = "$household:{$row->request_id}:";
            $plain = Crypt::decryptString($row->ciphertext);
            abort_unless(str_starts_with($plain, $prefix), 500);
            $archives[] = [
                'request_id' => $row->request_id, 'revision' => $row->revision,
                'conversations' => json_decode(substr($plain, strlen($prefix)), false, 512, JSON_THROW_ON_ERROR)->conversations,
            ];
        }

        return response()->json(['archives' => $archives])->header('Cache-Control', 'private, no-store');
    }
}
