<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductResetBackup
{
    public function digest(array $rows): string
    {
        $hash = hash_init('sha256');
        foreach ($rows as $table => $records) {
            hash_update($hash, $table);
            foreach ($records as $record) {
                hash_update($hash, json_encode($record, JSON_THROW_ON_ERROR));
            }
        }

        return hash_final($hash);
    }

    public function write(Business $business, array $rows): string
    {
        $path = "product-resets/{$business->id}/".Str::uuid().'.enc';
        $disk = Storage::disk('local');

        try {
            $payload = json_encode([
                'business' => $business->public_id, 'created_at' => now()->toIso8601String(), 'rows' => $rows,
            ], JSON_THROW_ON_ERROR);
            $encrypted = Crypt::encryptString(gzencode($payload));
            if (! $disk->put($path, $encrypted, 'private') || $this->read($path) !== $payload) {
                throw new \RuntimeException('The product backup failed verification.');
            }
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['reset' => 'HardFlow could not verify the private backup. No products were reset.']);
        }

        return $path;
    }

    public function read(string $path): string
    {
        $contents = Storage::disk('local')->get($path);

        return gzdecode(Crypt::decryptString($contents));
    }
}
