<?php
namespace RecordToko;

/**
 * What a failed Discogs call means for the person who pressed "Fetch now"
 * (0.7.7), as one word: 'refused' (Discogs does not take the token), 'rate'
 * (Discogs asks to slow down), 'error' (no answer, or one nobody can read) or
 * 'failed' (a bug or the shop itself: nothing to blame Discogs for).
 */
final class DiscogsFailure {
    public static function code( \Throwable $e ): string {
        if ( $e instanceof AuthException ) {
            return 'refused';
        }
        if ( $e instanceof RateLimitedException ) {
            return 'rate';
        }
        return $e instanceof \Error ? 'failed' : 'error';
    }
}
