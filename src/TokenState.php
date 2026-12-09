<?php
namespace RecordToko;

/**
 * What RecordToko knows about the Discogs token, kept in the sync state:
 * whether Discogs refused it on the last sync call (0.7.6), and which
 * Discogs user it belongs to. Both are tied to the token by a short tag (a
 * piece of its hash), so a new token never inherits what was known about
 * the old one.
 *
 * Next to that, the Discogs account the shop's records are linked to
 * ('account', 0.7.6). A token of another account does not quietly take its
 * place: it stays pending, and RecordToko leaves both accounts alone, until
 * the seller confirms the change or puts the old token back.
 */
class TokenState {
    private SyncStateStore $state;

    public function __construct( SyncStateStore $state ) {
        $this->state = $state;
    }

    /** Short tag of a token; the same value 0.7.5 stored in 'username_for'. */
    public static function tag( string $token ): string {
        return substr( md5( $token ), 0, 12 );
    }

    /** Discogs refused this token (HTTP 401/403) on a sync call. */
    public function refused( int $status, string $tokenTag ): void {
        $this->state->set( 'token_refused', (string) $status );
        $this->state->set( 'token_refused_for', $tokenTag );
    }

    /** A sync call got through: whatever was refused before is over. */
    public function reached(): void {
        if ( '' !== (string) $this->state->get( 'token_refused' ) ) {
            $this->state->set( 'token_refused', '' );
        }
    }

    /** HTTP status Discogs refused this token with; 0 when it did not. */
    public function refusedStatus( string $tokenTag ): int {
        if ( $tokenTag !== (string) $this->state->get( 'token_refused_for' ) ) {
            return 0;
        }
        return (int) $this->state->get( 'token_refused' );
    }

    /** The Discogs user of this token as last looked up; '' when not known. */
    public function username( string $tokenTag ): string {
        if ( $tokenTag !== (string) $this->state->get( 'username_for' ) ) {
            return '';
        }
        return (string) $this->state->get( 'username' );
    }

    /** The user of the token is not known (a new token not checked yet). */
    public function forget(): void {
        $this->keepAccount();
        $this->state->set( 'username', '' );
        $this->state->set( 'username_for', '' );
    }

    /** Discogs says this token belongs to $username. */
    public function lookedUp( string $username, string $tokenTag ): void {
        $this->state->set( 'username', $username );
        $this->state->set( 'username_for', $tokenTag );
    }

    /**
     * Discogs says this token belongs to $username. Returns 'first' (no account
     * known yet: this one is the shop's), 'same' (the shop's account) or
     * 'changed' (another account: pending until confirmed).
     */
    public function observe( string $username, string $tokenTag ): string {
        $this->keepAccount();
        $this->lookedUp( $username, $tokenTag );
        $account = $this->account();
        if ( '' === $account ) {
            $this->state->set( 'account', $username );
            $this->state->set( 'account_new', '' );
            return 'first';
        }
        if ( self::same( $account, $username ) ) {
            $this->state->set( 'account_new', '' );
            return 'same';
        }
        $this->state->set( 'account_new', $username );
        return 'changed';
    }

    /** The Discogs account the shop's records are linked to; '' when not known yet. */
    public function account(): string {
        return (string) $this->state->get( 'account' );
    }

    /**
     * The other account this token belongs to, while the seller has not
     * confirmed it; '' when there is none (or the token changed since).
     */
    public function pending( string $tokenTag ): string {
        $new = (string) $this->state->get( 'account_new' );
        if ( '' === $new || self::same( $new, $this->account() ) || ! self::same( $new, $this->username( $tokenTag ) ) ) {
            return '';
        }
        return $new;
    }

    /**
     * The seller confirms that the shop now sells from the pending account.
     * The order bookkeeping of the old account means nothing for the new one:
     * its orders count from $now on, and the cancel check starts afresh.
     * Returns the confirmed account; '' when nothing was pending.
     */
    public function confirm( string $tokenTag, string $now ): string {
        $new = $this->pending( $tokenTag );
        if ( '' === $new ) {
            return '';
        }
        $this->state->set( 'account', $new );
        $this->state->set( 'account_new', '' );
        $this->state->set( 'orders_cursor', $now );
        $this->state->set( 'orders_seen', '[]' );
        $this->state->set( 'cancels_since', '' );
        $this->state->set( 'cancels_seen', '[]' );
        return $new;
    }

    /** Before 0.7.6 only the token's username was kept: that is the account the shop synced with. */
    private function keepAccount(): void {
        if ( '' === $this->account() && '' !== (string) $this->state->get( 'username' ) ) {
            $this->state->set( 'account', (string) $this->state->get( 'username' ) );
        }
    }

    private static function same( string $a, string $b ): bool {
        return '' !== $a && strtolower( $a ) === strtolower( $b );
    }
}
