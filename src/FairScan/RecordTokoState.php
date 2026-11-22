<?php
namespace RecordToko\FairScan;

/**
 * Will a scan reach Discogs? Read from RecordToko's own settings
 * (RecordToko_Sync_Scheduler::sync_settings(): practice on, push on, delete
 * off by default) plus the two things its push needs: a Discogs token and
 * Action Scheduler. The app warns when a scan will not reach Discogs, or when
 * RecordToko deletes listings instead of setting them to Draft.
 */
final class RecordTokoState {
	/**
	 * @param array<string, mixed> $settings stored RecordToko sync settings
	 * @param bool $hasToken     a Discogs token is saved
	 * @param bool $hasScheduler Action Scheduler is there (WooCommerce ships it)
	 * @return array{updates: bool, deletes: bool, reason: ?string} reason: inactive|practice|push_off|no_token|null
	 */
	public static function from( bool $active, array $settings, bool $hasToken = true, bool $hasScheduler = true ): array {
		$s = array_merge(
			array(
				'practice'     => '1',
				'enabled_push' => '1',
				'delete_mode'  => '0',
			),
			$settings
		);
		$reason = null;
		if ( ! $active ) {
			$reason = 'inactive';
		} elseif ( '1' === (string) $s['practice'] ) {
			$reason = 'practice';
		} elseif ( '1' !== (string) $s['enabled_push'] || ! $hasScheduler ) {
			$reason = 'push_off';
		} elseif ( ! $hasToken ) {
			$reason = 'no_token';
		}
		return array(
			'updates' => null === $reason,
			'deletes' => $active && '1' === (string) $s['delete_mode'],
			'reason'  => $reason,
		);
	}
}
