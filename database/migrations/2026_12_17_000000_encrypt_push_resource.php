<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The push service address is a capability URL: whoever holds it can send
 * to the device. It is now stored encrypted with APP_KEY, like the client's
 * key and auth secret (PR 127).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rewrite(fn (string $value): string => Crypt::encryptString($value));
    }

    public function down(): void
    {
        $this->rewrite(fn (string $value): string => Crypt::decryptString($value));
    }

    /**
     * @param  Closure(string): string  $change
     */
    private function rewrite(Closure $change): void
    {
        DB::table('push_subscriptions')->select(['id', 'push_resource'])->chunkById(500, function ($rows) use ($change): void {
            foreach ($rows as $row) {
                DB::table('push_subscriptions')->where('id', $row->id)->update(['push_resource' => $change((string) $row->push_resource)]);
            }
        });
    }
};
