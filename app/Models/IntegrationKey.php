<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** A-10 — a machine credential for an integration endpoint (V-13),
 *  NOT a user: least-privilege scope, rotatable, revocable. The
 *  plaintext token is shown exactly once at mint time; only its
 *  SHA-256 hash is stored. */
#[Fillable(['name', 'scope', 'token_hash', 'token_hint', 'last_used_at', 'expires_at', 'revoked_at'])]
class IntegrationKey extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const SCOPES = ['lab_analyzer', 'pacs', 'payment'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (IntegrationKey $m) => $m->created_by ??= Auth::id());
        static::updating(fn (IntegrationKey $m) => $m->updated_by = Auth::id());
    }

    /** Mint a key — returns [model, plaintext-token]. The plaintext
     *  leaves this method once; storage only ever sees the hash. */
    public static function mint(string $name, string $scope, ?\DateTimeInterface $expiresAt = null): array
    {
        $token = 'ik_'.Str::random(56);

        $key = static::create([
            'name' => mb_substr(trim($name), 0, 80),
            'scope' => $scope,
            'token_hash' => static::hashToken($token),
            'token_hint' => substr($token, 0, 8),
            'expires_at' => $expiresAt,
        ]);

        return [$key, $token];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
