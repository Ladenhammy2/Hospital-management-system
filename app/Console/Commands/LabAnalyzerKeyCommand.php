<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\IntegrationKey;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/** A-10 — lifecycle for analyzer integration keys: mint, rotate,
 *  revoke. The plaintext token prints ONCE — only its hash is
 *  stored, so it cannot be recovered later. */
class LabAnalyzerKeyCommand extends Command
{
    protected $signature = 'lab:analyzer-key
        {action : mint | rotate | revoke | list}
        {name? : analyzer name for mint, or key id for rotate/revoke}
        {--branch= : branch code (defaults to the first branch)}
        {--expires= : ISO date/datetime the key stops working}';

    protected $description = 'Manage B6.10 analyzer integration keys (A-10 machine credentials)';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'mint' => $this->mint(),
            'rotate' => $this->rotate(),
            'revoke' => $this->revoke(),
            'list' => $this->list(),
            default => $this->bad("Unknown action '{$this->argument('action')}' — mint|rotate|revoke|list."),
        };
    }

    private function mint(): int
    {
        $name = $this->argument('name');
        if (! $name) {
            return $this->bad('mint needs a name — e.g. lab:analyzer-key mint cobas-6000');
        }

        $branch = $this->branch();
        if (! $branch) {
            return $this->bad('No branch found — pass --branch=CODE.');
        }
        TenantContext::set($branch->company_id, $branch->id);

        $expires = $this->option('expires') ? new \DateTimeImmutable($this->option('expires')) : null;
        [$key, $token] = IntegrationKey::mint($name, 'lab_analyzer', $expires);

        $this->components->info("Integration key #{$key->id} minted for '{$key->name}' ({$branch->code}).");
        $this->warn('Store this token now — it is shown once and only its hash is kept:');
        $this->line("    {$token}");

        return self::SUCCESS;
    }

    private function rotate(): int
    {
        $old = $this->find($this->argument('name'));
        if (! $old) {
            return $this->bad('Key not found.');
        }

        TenantContext::set($old->company_id, $old->branch_id);
        [$new, $token] = IntegrationKey::mint($old->name, 'lab_analyzer', $old->expires_at);
        $old->forceFill(['revoked_at' => now()])->saveQuietly();

        $this->components->info("Key #{$old->id} revoked; successor #{$new->id} minted for '{$new->name}'.");
        $this->warn("New token (shown once):\n    {$token}");

        return self::SUCCESS;
    }

    private function revoke(): int
    {
        $key = $this->find($this->argument('name'));
        if (! $key) {
            return $this->bad('Key not found.');
        }
        $key->forceFill(['revoked_at' => now()])->saveQuietly();
        $this->components->info("Key #{$key->id} ('{$key->name}') revoked — calls now get 401.");

        return self::SUCCESS;
    }

    private function list(): int
    {
        $rows = IntegrationKey::withoutGlobalScopes()->where('scope', 'lab_analyzer')
            ->orderByDesc('id')->get()
            ->map(fn ($k) => [
                $k->id, $k->name, $k->token_hint.'…', $k->branch_id,
                $k->last_used_at ?? 'never',
                $k->isActive() ? 'active' : 'revoked/expired',
            ]);
        $this->table(['id', 'name', 'hint', 'branch', 'last used', 'state'], $rows);

        return self::SUCCESS;
    }

    private function branch(): ?Branch
    {
        return $this->option('branch')
            ? Branch::withoutGlobalScopes()->where('code', $this->option('branch'))->first()
            : Branch::withoutGlobalScopes()->first();
    }

    private function find(?string $id): ?IntegrationKey
    {
        return $id ? IntegrationKey::withoutGlobalScopes()->find((int) $id) : null;
    }

    private function bad(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }
}
