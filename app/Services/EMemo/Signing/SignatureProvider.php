<?php

namespace App\Services\EMemo\Signing;

use App\Models\User;

/**
 * How a signer proves it is them at the moment of signing (FR-2.2). Today a
 * stored signature image plus re-authentication (decision D1); a PKI
 * provider can implement the same contract in phase 3 without touching the
 * dispatch flow.
 */
interface SignatureProvider
{
    /** Stored on the memo as signature_method. */
    public function method(): string;

    /** True when the credential re-authenticates the person signing. */
    public function authenticate(User $signer, string $credential): bool;
}
