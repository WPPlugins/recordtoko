<?php
/**
 * All texts the app shows, translated on the server (gettext) and handed to
 * the JavaScript as one object. Placeholders: %d / %s, or %1$s, %2$d … when a
 * text has more than one.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RTFS_Strings {
	public static function all(): array {
		return array(
			'appName'         => __( 'Scanner', 'recordtoko' ),
			'tabScan'         => __( 'Scan', 'recordtoko' ),
			'tabToday'        => __( 'Today', 'recordtoko' ),
			'tabSearch'       => __( 'Search', 'recordtoko' ),
			'tabStickers'     => __( 'Stickers', 'recordtoko' ),

			// Scan screen.
			'aim'             => __( 'Point the camera at a QR sticker', 'recordtoko' ),
			'startCamera'     => __( 'Start camera', 'recordtoko' ),
			/* translators: %s: error message from the browser */
			'noCamera'        => __( 'Camera not available: %s', 'recordtoko' ),
			'nextCustomer'    => __( 'Next customer', 'recordtoko' ),
			/* translators: %d: number of the current customer today (1, 2, 3 …) */
			'customerNr'      => __( 'Customer %d', 'recordtoko' ),
			'saleEmpty'       => __( 'nothing scanned yet', 'recordtoko' ),
			/* translators: %d: number of the new customer today */
			'newCustomer'     => __( 'Customer %d — new sale', 'recordtoko' ),
			/* translators: 1: customer number today, 2: time of the first scan */
			'saleNrAt'        => __( 'Customer %1$d · %2$s', 'recordtoko' ),
			'searchInstead'   => __( 'Search', 'recordtoko' ),
			'foreign'         => __( 'Not one of our QR codes', 'recordtoko' ),
			'notFound'        => __( 'Not found in the shop', 'recordtoko' ),

			// Confirm card.
			'sold'            => __( 'Sold', 'recordtoko' ),
			'cancel'          => __( 'Cancel', 'recordtoko' ),
			'close'           => __( 'Close', 'recordtoko' ),
			'shopOnly'        => __( 'Shop only (not on Discogs)', 'recordtoko' ),
			'jobLot'          => __( 'Job lot', 'recordtoko' ),
			'media'           => __( 'Media', 'recordtoko' ),
			'sleeve'          => __( 'Sleeve', 'recordtoko' ),
			'catno'           => __( 'Cat. no.', 'recordtoko' ),
			/* translators: %d: copies in stock */
			'inStock'         => __( 'In stock: %d', 'recordtoko' ),
			'offlineCard'     => __( 'No connection: details unknown. The sale is sent as soon as there is a connection.', 'recordtoko' ),
			/* translators: %s: product code from the QR */
			'codeOnly'        => __( 'Code %s', 'recordtoko' ),

			// Results.
			'resSold'         => __( 'Taken offline', 'recordtoko' ),
			/* translators: %d: copies still in stock */
			'resLeft'         => __( '%d left', 'recordtoko' ),
			'resAlready'      => __( 'Already offline / sold — nothing changed', 'recordtoko' ),
			'resDuplicate'    => __( 'Already processed', 'recordtoko' ),
			'resUnmanaged'    => __( 'Made to order — nothing to take offline', 'recordtoko' ),
			'resQueued'       => __( 'Saved — sent as soon as there is a connection', 'recordtoko' ),
			'resFailed'       => __( 'Failed', 'recordtoko' ),
			'resRestored'     => __( 'Back on sale', 'recordtoko' ),
			'resNothing'      => __( 'Nothing to undo', 'recordtoko' ),
			'raiseDiscogs'    => __( 'Raise the quantity on Discogs yourself (RecordToko never raises it).', 'recordtoko' ),

			// Today screen.
			'todayEmpty'      => __( 'No scans today.', 'recordtoko' ),
			/* translators: %s: time of day */
			'saleAt'          => __( 'Customer at %s', 'recordtoko' ),
			/* translators: %d: number of records */
			'recordOne'       => _n( '%d record', '%d records', 1, 'recordtoko' ),
			/* translators: %d: number of records */
			'recordMany'      => _n( '%d record', '%d records', 2, 'recordtoko' ),
			'undoSale'        => __( 'Undo whole sale', 'recordtoko' ),
			/* translators: %d: number of records */
			'undoSaleAsk'     => __( 'Put %d record(s) of this customer back on sale?', 'recordtoko' ),
			'undo'            => __( 'Undo', 'recordtoko' ),
			'undoAsk'         => __( 'Put this record back on sale?', 'recordtoko' ),
			'stPending'       => __( 'waiting for connection', 'recordtoko' ),
			'stSold'          => __( 'processed', 'recordtoko' ),
			'stNotSold'       => __( 'not sold', 'recordtoko' ),
			'stFailed'        => __( 'failed', 'recordtoko' ),
			'stUndoPending'   => __( 'undo waiting for connection', 'recordtoko' ),
			'stUndone'        => __( 'undone', 'recordtoko' ),
			'stUndoFailed'    => __( 'undo failed', 'recordtoko' ),
			/* translators: %d: number of scans not yet sent */
			'pendingBanner'   => __( '%d waiting for a connection', 'recordtoko' ),
			'sendNow'         => __( 'Send now', 'recordtoko' ),
			/* translators: %d: number of scans that failed */
			'failedBanner'    => __( '%d failed — see Today', 'recordtoko' ),
			'retry'           => __( 'Try again', 'recordtoko' ),
			'loggedOut'       => __( 'You are logged out. Your scans are kept; log in to send them.', 'recordtoko' ),
			'logIn'           => __( 'Log in', 'recordtoko' ),
			'noRecordToko'    => __( 'RecordToko is not active: Discogs is not updated.', 'recordtoko' ),
			'rtkPractice'     => __( 'RecordToko is in practice mode: Discogs is not updated.', 'recordtoko' ),
			'rtkPushOff'      => __( 'RecordToko does not send shop sales to Discogs (setting off): Discogs is not updated.', 'recordtoko' ),
			'rtkNoToken'      => __( 'RecordToko has no Discogs token: Discogs is not updated.', 'recordtoko' ),
			'rtkDeletes'      => __( 'Careful: RecordToko deletes the Discogs listing on a sale instead of setting it to Draft (setting).', 'recordtoko' ),
			'storageLost'     => __( 'Could not save on this phone. Close the app completely and open it again, then repeat this.', 'recordtoko' ),
			'noStorage'       => __( 'This browser does not keep your scans: keep the app open until everything is sent.', 'recordtoko' ),
			'cameraDenied'    => __( 'Camera not allowed. Allow the camera for this site in the browser settings, then tap Start camera.', 'recordtoko' ),
			'cameraBySite'    => __( 'The shop blocks the camera (Permissions-Policy camera=()). Set it to camera=(self) in the server settings.', 'recordtoko' ),
			'orderMode'       => __( 'Each scan is recorded as an order (setting).', 'recordtoko' ),
			'offline'         => __( 'Offline', 'recordtoko' ),
			'language'        => __( 'Language', 'recordtoko' ),

			// Search screen.
			'searchPlaceholder' => __( 'Artist, title, cat. no., SKU or Discogs number', 'recordtoko' ),
			'searchMin'       => __( 'Type at least 2 characters.', 'recordtoko' ),
			'clearSearch'     => __( 'Clear search', 'recordtoko' ),
			'noResults'       => __( 'No results.', 'recordtoko' ),
			'printSticker'    => __( 'Print sticker', 'recordtoko' ),
			'needOnline'      => __( 'This needs a connection.', 'recordtoko' ),

			// Stickers screen.
			'fLP'             => __( 'LP', 'recordtoko' ),
			'fSingle'         => __( 'Singles', 'recordtoko' ),
			'fOther'          => __( 'Other', 'recordtoko' ),
			'fAll'            => __( 'All', 'recordtoko' ),
			'onlyMissing'     => __( 'Only without a sticker', 'recordtoko' ),
			'onlyChanged'     => __( 'Only with a changed price', 'recordtoko' ),
			'selectAll'       => __( 'Select all', 'recordtoko' ),
			'selectNone'      => __( 'Select none', 'recordtoko' ),
			/* translators: %d: number of selected stickers */
			'printN'          => __( 'Print (%d)', 'recordtoko' ),
			'loadMore'        => __( 'Load more', 'recordtoko' ),
			/* translators: 1: shown, 2: total */
			'shownOf'         => __( '%1$d of %2$d', 'recordtoko' ),
			/* translators: %s: date the sticker was printed */
			'printedOn'       => __( 'sticker %s', 'recordtoko' ),
			'shopPriceUsed'   => __( 'Discogs price unknown: shop price on the sticker', 'recordtoko' ),
			/* translators: %s: the price as the shop shows it, e.g. "€17,99" */
			'shopPrice'       => __( 'Shop %s', 'recordtoko' ),
			/* translators: %s: the Discogs price of the record, e.g. "€19,95" */
			'discogsPrice'    => __( 'Discogs %s', 'recordtoko' ),
			'onSticker'       => __( 'This price goes on the sticker', 'recordtoko' ),
			/* translators: %s: the price printed on the sticker, for example "€ 17,50" */
			'priceChanged'    => __( 'Price changed since printing (sticker: %s)', 'recordtoko' ),
			'printedAsk'      => __( 'Did the stickers come out right? Then they are marked as printed.', 'recordtoko' ),
			'markedPrinted'   => __( 'Marked as printed', 'recordtoko' ),
			/* translators: %s: error */
			'printFailed'     => __( 'Printing failed: %s', 'recordtoko' ),
			'listEmpty'       => __( 'Nothing to show with these filters.', 'recordtoko' ),
			/* translators: %d: maximum number of stickers per print */
			'maxStickers'     => __( 'At most %d stickers at a time.', 'recordtoko' ),
			'error'           => __( 'Something went wrong.', 'recordtoko' ),
		);
	}
}
