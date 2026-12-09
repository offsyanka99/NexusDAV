<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Emails are compared as stored, against the lower-cased input. SQLite's
 * lower() folds ASCII only, so an earlier migration could leave "É" in a
 * stored email. Lower-case those in PHP. Two accounts that would then share
 * an email stop the migration before anything changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = [];

        foreach (DB::table('users')->whereNotNull('email')->where('email', '!=', '')->orderBy('id')->get(['username', 'email']) as $user) {
            $accounts[mb_strtolower((string) $user->email)][] = (string) $user->username;
        }

        $collisions = array_filter($accounts, static fn (array $usernames): bool => count($usernames) > 1);

        if ($collisions !== []) {
            throw new RuntimeException(
                'These accounts have the same email when case is ignored: '
                .implode('; ', array_map(static fn (array $usernames): string => implode(', ', $usernames), $collisions))
                .'. Change the email of one of each in the admin panel, then start again.'
            );
        }

        foreach (['users', 'principals'] as $table) {
            DB::table($table)->whereNotNull('email')->select(['id', 'email'])->chunkById(500, function ($rows) use ($table): void {
                foreach ($rows as $row) {
                    $lower = mb_strtolower((string) $row->email);

                    if ($lower !== $row->email) {
                        DB::table($table)->where('id', $row->id)->update(['email' => $lower]);
                    }
                }
            }, 'id');
        }
    }

    public function down(): void
    {
        // Data only: the original case is not kept.
    }
};
