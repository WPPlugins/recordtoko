<?php
namespace RecordToko\FairScan;

/**
 * Scan ids the server has already acted on, so a scan replayed from the
 * offline queue (or sent twice) changes stock only once. Sells are stored
 * under their scan id, undos under "undo:<scan id>". Before a sale writes the
 * stock it is stored as 'intent' with its target stock (and in Shop mode the
 * order it created), so a request that dies between the stock write and the
 * final log write is still recognised (RTFS_Sales::sale_done()).
 */
final class ScanLog {
	private const MAX_ENTRIES = 5000;

	/** @var array<string, array{action: string, product: int, time: int, order: int, copies: ?int, target: ?int, user: int}> */
	private $entries = array();

	public function has( string $scanId ): bool {
		return isset( $this->entries[ $scanId ] );
	}

	public function get( string $scanId ): ?array {
		return $this->entries[ $scanId ] ?? null;
	}

	/**
	 * @param array $extra optional: order (int, order created in order mode),
	 *                     copies (int, Discogs copies when the sale happened),
	 *                     target (int, the stock this sale writes; for 'intent'),
	 *                     user (int, the WordPress user who scanned; 0 = unknown).
	 */
	public function add( string $scanId, string $action, int $productId, int $time, array $extra = array() ): void {
		$this->entries[ $scanId ] = array(
			'action'  => $action,
			'product' => $productId,
			'time'    => $time,
			'order'   => (int) ( $extra['order'] ?? 0 ),
			'copies'  => isset( $extra['copies'] ) ? (int) $extra['copies'] : null,
			'target'  => isset( $extra['target'] ) ? (int) $extra['target'] : null,
			'user'    => (int) ( $extra['user'] ?? 0 ),
		);
	}

	public function prune( int $now, int $maxAgeDays = 30 ): void {
		$cutoff        = $now - $maxAgeDays * 86400;
		$this->entries = array_filter(
			$this->entries,
			static function ( array $e ) use ( $cutoff ): bool {
				return $e['time'] >= $cutoff;
			}
		);
		if ( count( $this->entries ) > self::MAX_ENTRIES ) {
			uasort(
				$this->entries,
				static function ( array $a, array $b ): int {
					return $a['time'] <=> $b['time'];
				}
			);
			$this->entries = array_slice( $this->entries, -self::MAX_ENTRIES, null, true );
		}
	}

	public function toArray(): array {
		return $this->entries;
	}

	public static function fromArray( array $data ): self {
		$log = new self();
		foreach ( $data as $id => $e ) {
			if ( ! is_array( $e ) || ! isset( $e['action'], $e['product'], $e['time'] ) || ! is_string( $e['action'] ) ) {
				continue;
			}
			$log->add( (string) $id, $e['action'], (int) $e['product'], (int) $e['time'], $e );
		}
		return $log;
	}
}
