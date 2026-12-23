<?php

namespace App\Console\Commands;

use App\Actions\ResetProductsAction;
use App\Models\AuditLog;
use App\Models\Business;
use App\Support\ProductResetBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class RestoreProducts extends Command
{
    protected $signature = 'hardflow:restore-products {reset : Audit ID of the product reset}';

    protected $description = 'Recover a verified product reset without replacing any existing records';

    public function handle(ProductResetBackup $backup): int
    {
        try {
            $audit = AuditLog::where('action', 'products.reset')->findOrFail($this->argument('reset'));
            $business = Business::findOrFail($audit->business_id);
            $data = json_decode($backup->read($audit->old_values['backup']), true, flags: JSON_THROW_ON_ERROR);
            $rows = $data['rows'];
            if ($data['business'] !== $business->public_id || array_keys($rows) !== array_keys(ResetProductsAction::TABLES)
                || ! hash_equals($audit->old_values['digest'], $backup->digest($rows))) {
                throw new RuntimeException('The backup does not match this reset.');
            }
            $this->info("{$business->name} ({$business->code}) · {$audit->created_at} · ".count($rows['products']).' products');
            if (! $this->confirm('Restore these products and their stock history?')) {
                return self::SUCCESS;
            }

            DB::transaction(function () use ($audit, $business, $rows) {
                $audit->newQuery()->whereKey($audit->id)->lockForUpdate()->firstOrFail();
                if (AuditLog::where('action', 'products.restored')->where('subject_type', AuditLog::class)
                    ->where('subject_id', $audit->id)->exists()) {
                    throw new RuntimeException('This reset has already been restored.');
                }
                foreach ($rows as $table => $records) {
                    foreach (array_chunk($records, 50) as $batch) {
                        foreach ($batch as $record) {
                            if ($record['business_id'] !== $business->id) {
                                throw new RuntimeException('Unexpected business in the product backup.');
                            }
                        }
                        DB::table($table)->insert($batch);
                    }
                }

                AuditLog::create([
                    'business_id' => $business->id, 'action' => 'products.restored',
                    'subject_type' => AuditLog::class, 'subject_id' => $audit->id,
                    'reason' => 'Server administrator restored product reset #'.$audit->id,
                    'new_values' => ['counts' => array_map('count', $rows)],
                ]);
            });

            $this->info('Products and stock history restored.');

            return self::SUCCESS;
        } catch (Throwable $error) {
            report($error);
            $this->error('Restore failed. No records were replaced. Check the backup, reference data and any reused SKUs or barcodes.');

            return self::FAILURE;
        }
    }
}
