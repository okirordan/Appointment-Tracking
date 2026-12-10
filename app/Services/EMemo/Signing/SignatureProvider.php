<?php

namespace App\Services\EMemo\Signing;

use App\Models\EMemo\Memo;
use App\Models\User;
use Closure;

/**
 * How a signer proves it is them at the moment of signing (FR-2.2). Today a
 * stored signature image plus a one-time code (decision D1); a PKI provider
 * can implement the same contract in phase 3 without touching the dispatch
 * flow.
 */
interface SignatureProvider
{
    /** Stored on the memo as signature_method. */
    public function method(): string;

    /**
     * Check the code for this person and this memo. Null when it is wrong.
     * Otherwise a closure that uses the code up: call it inside the
     * transaction that signs the memo, so a submission that fails leaves the
     * code usable. It returns false when the code was used in the meantime.
     *
     * @return (Closure(): bool)|null
     */
    public function authenticate(User $signer, Memo $memo, string $code): ?Closure;
}
