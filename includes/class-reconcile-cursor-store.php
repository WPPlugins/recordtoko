<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Options-backed adapter for \RecordToko\ReconcileCursorStore (0.7.6): where
 * a daily reconciliation in portions keeps its place between background jobs.
 *
 * The place is one small option; what each inventory page leaves for the end
 * of the run is an option of its own (a part), so no single row holds a big
 * shop's inventory. None is autoloaded, and a part is dropped from the object
 * cache once written or read: kept there, a hundred parts would add up to the
 * whole inventory in memory after all. Ending the run removes every row.
 */
class RecordToko_Reconcile_Cursor_Store implements \RecordToko\ReconcileCursorStore {
    const CURSOR = 'recordtoko_reconcile_run';
    const PART   = 'recordtoko_reconcile_part_';

    public function cursor(): ?array {
        $cursor = get_option( self::CURSOR, null );
        return is_array( $cursor ) ? $cursor : null;
    }

    public function storeCursor( ?array $cursor ): void {
        if ( null !== $cursor ) {
            update_option( self::CURSOR, $cursor, false );
            return;
        }
        // Parts are numbered from 0 without gaps; a portion that stopped before it kept its
        // place may have written some past the count, so go on while there are any.
        $parts = (int) ( $this->cursor()['parts'] ?? 0 );
        for ( $n = 0; $n < $parts || false !== get_option( self::PART . $n, false ); $n++ ) {
            delete_option( self::PART . $n );
        }
        delete_option( self::CURSOR );
    }

    public function part( int $n ): array {
        $part = get_option( self::PART . $n, array() );
        wp_cache_delete( self::PART . $n, 'options' );
        return is_array( $part ) ? $part : array();
    }

    public function storePart( int $n, array $part ): void {
        update_option( self::PART . $n, $part, false );
        wp_cache_delete( self::PART . $n, 'options' );
    }
}
