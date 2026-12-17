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
			'location'        => __( 'Location', 'recordtoko' ),
			/* translators: %s: where the record is kept, the seller's own location on Discogs (for example "Box 12") */
			'locationIs'      => __( 'Location: %s', 'recordtoko' ),
			/* translators: %s: date the sticker was printed, for example "08-12" */
			'stickerPrinted'  => __( 'Sticker printed %s', 'recordtoko' ),
			'noStickerYet'    => __( 'No sticker yet', 'recordtoko' ),
			'hasSticker'      => __( 'Has a sticker', 'recordtoko' ),
			'noStickerAfterAll' => __( 'No sticker after all', 'recordtoko' ),
			'noStickerAsk'    => __( 'Mark as without a sticker? The record then shows under "Only without a sticker" again.', 'recordtoko' ),
			'markedNoSticker' => __( 'Marked as without a sticker', 'recordtoko' ),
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
			'orderClosed'     => __( 'The order of this sale was already cancelled or refunded in WooCommerce, so the stock was left as it is. Check it in the shop.', 'recordtoko' ),
			'undoneKept'      => __( 'Sale undone, the record stays off sale', 'recordtoko' ),
			'discogsBuyers'   => __( 'It was sold on Discogs too, so this copy is for the buyer there.', 'recordtoko' ),
			'discogsCancelled' => __( 'Its Discogs order was cancelled since, so nobody is waiting for this copy: put it back on sale yourself, in the shop and on Discogs.', 'recordtoko' ),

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
			'undoBackAsk'     => __( 'Did the customer bring it back? Then it is for the buyer on Discogs.', 'recordtoko' ),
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
			/* translators: %d: number of scans sent later that the shop did not book as sold */
			'notSoldBanner'   => __( '%d not sold — see Today', 'recordtoko' ),
			/* translators: %d: number of scans sent later that the shop did not book as sold */
			'notSoldToast'    => __( 'Sent, but not sold (%d): already offline or sold', 'recordtoko' ),
			'notSoldCheck'    => __( 'The record was handed over, but the shop did not book the sale. Check your shop orders and Discogs: it may be sold twice.', 'recordtoko' ),
			'checked'         => __( 'Checked', 'recordtoko' ),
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
			// 0.8.1: sold records hidden in Search unless the setting shows them.
			'settings'        => __( 'Settings', 'recordtoko' ),
			'showSold'        => __( 'Show sold records in Search', 'recordtoko' ),
			'showSoldHint'    => __( 'Off: Search shows the records in stock, with a button for the sold ones it found. Scanning a sticker still opens the record. Kept on this phone.', 'recordtoko' ),
			/* translators: %s: number of records, or 20+ */
			'soldHiddenOne'   => _n( '%s sold record not shown', '%s sold records not shown', 1, 'recordtoko' ),
			/* translators: %s: number of records, or 20+ */
			'soldHiddenMany'  => _n( '%s sold record not shown', '%s sold records not shown', 2, 'recordtoko' ),
			'showSoldNow'     => __( 'Show', 'recordtoko' ),
			// 0.8.2: what is on the sticker, for the whole shop (Settings, shop managers).
			'stickerShop'     => __( 'Sticker (whole shop)', 'recordtoko' ),
			'stickerOpen'     => __( 'What is on the sticker', 'recordtoko' ),
			'stickerHeading'  => __( 'What is on your sticker?', 'recordtoko' ),
			'stickerTitleLine' => __( 'Artist – Title', 'recordtoko' ),
			'stickerLines1'   => __( '1 line', 'recordtoko' ),
			'stickerLines2'   => __( '2 lines', 'recordtoko' ),
			'stickerLabel'    => __( 'Label · cat. no.', 'recordtoko' ),
			'stickerFormat'   => __( 'Format · year', 'recordtoko' ),
			'stickerGrade'    => __( 'Grading', 'recordtoko' ),
			'stickerLocation' => __( 'Location (black bar)', 'recordtoko' ),
			'stickerPrice'    => __( 'Price', 'recordtoko' ),
			'stickerPriceNone' => _x( 'None', 'price on the sticker', 'recordtoko' ),
			'stickerPriceShop' => _x( 'Shop', 'price on the sticker', 'recordtoko' ),
			'stickerPriceDiscogs' => _x( 'Discogs', 'price on the sticker', 'recordtoko' ),
			/* translators: %d: about how many stickers of this length fit on one roll */
			'perRoll'         => __( 'about %d per roll', 'recordtoko' ),
			/* translators: 1: which example, 2: how many examples */
			'stickerSample'   => __( 'Example %1$d of %2$d', 'recordtoko' ),
			'stickerPrev'     => __( 'Previous example', 'recordtoko' ),
			'stickerNext'     => __( 'Next example', 'recordtoko' ),
			'stickerOffline'  => __( 'No preview or saving without a connection.', 'recordtoko' ),
			'stickerSave'     => __( 'Save', 'recordtoko' ),
			'stickerSaved'    => __( 'Saved: stickers printed from now on get this layout, on every phone.', 'recordtoko' ),
			'stickerSaveFailed' => __( 'Not saved. Try again.', 'recordtoko' ),
			/* translators: 1: sticker length in mm when the print job started, 2: the length now */
			'lengthChanged'   => __( 'This job started with %1$s mm stickers; they are now %2$s mm (sticker settings changed). Check the paper size in the print dialog.', 'recordtoko' ),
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

			// Stickers: printing everything since a moment (0.7.6).
			'sinceLabel'      => __( 'Listed on Discogs', 'recordtoko' ),
			'sinceAny'        => __( 'Any time', 'recordtoko' ),
			'sinceHour'       => __( 'Last hour', 'recordtoko' ),
			'sinceToday'      => __( 'Today', 'recordtoko' ),
			'sinceAt'         => __( 'From…', 'recordtoko' ),
			/* translators: %s: a time ("14:00"), or a date and time */
			'sinceFrom'       => __( 'Since %s: newest on top, printed in this order.', 'recordtoko' ),
			'sinceNote'       => __( 'With automatic import on, new Discogs listings reach the shop within about 5 minutes: the last few may not be here yet.', 'recordtoko' ),
			/* translators: %s: when the record was put on Discogs, a time ("14:03") or a date and time */
			'listedAt'        => __( 'listed %s', 'recordtoko' ),
			'perRecord'       => __( 'Stickers per record', 'recordtoko' ),
			/* translators: a choice under "Stickers per record": one sticker for each record */
			'perRecordOne'    => __( '1', 'recordtoko' ),
			/* translators: a choice under "Stickers per record": a sticker for every copy in stock */
			'perRecordAll'    => __( 'All copies', 'recordtoko' ),
			'fewer'           => __( 'One sticker less', 'recordtoko' ),
			'more'            => __( 'One sticker more', 'recordtoko' ),
			/* translators: %d: number of stickers */
			'stickerOne'      => _n( '%d sticker', '%d stickers', 1, 'recordtoko' ),
			/* translators: %d: number of stickers */
			'stickerMany'     => _n( '%d sticker', '%d stickers', 2, 'recordtoko' ),
			/* translators: %d: number of stickers */
			'printAllN'       => __( 'Print all %d', 'recordtoko' ),

			// Stickers: the queue (0.7.6).
			'queueTitle'      => __( 'Sticker queue', 'recordtoko' ),
			/* translators: %s: number of stickers, for example "5 stickers" */
			'queueN'          => __( 'Queue: %s', 'recordtoko' ),
			'view'            => __( 'View', 'recordtoko' ),
			'print'           => __( 'Print', 'recordtoko' ),
			'clear'           => __( 'Clear', 'recordtoko' ),
			'remove'          => __( 'Remove', 'recordtoko' ),
			'queueEmpty'      => __( 'The queue is empty. Tick records in the list, or add one from its card in Search.', 'recordtoko' ),
			'clearQueue'      => __( 'Empty the queue', 'recordtoko' ),
			'clearQueueAsk'   => __( 'Empty the sticker queue?', 'recordtoko' ),
			'queueCleared'    => __( 'Sticker queue emptied', 'recordtoko' ),
			'queueNotKept'    => __( 'This browser does not keep the sticker queue: print it before you close the app.', 'recordtoko' ),
			'addToQueue'      => __( 'Add to sticker queue', 'recordtoko' ),
			'removeFromQueue' => __( 'Remove from sticker queue', 'recordtoko' ),
			/* translators: %s: number of stickers in the queue, for example "5 stickers" */
			'addedToQueue'    => __( 'In the sticker queue (%s)', 'recordtoko' ),
			'removedFromQueue' => __( 'Removed from the sticker queue', 'recordtoko' ),

			// Stickers: the numbered print job (0.7.6).
			/* translators: %s: number of stickers, for example "45 stickers" */
			'jobTitle'        => __( 'Print job: %s', 'recordtoko' ),
			/* translators: 1: when the print job was made, 2: stickers that came out right, 3: all stickers of the job */
			'jobRow'          => __( 'Print job %1$s: %2$d of %3$d printed fine', 'recordtoko' ),
			/* translators: 1: when the print job was made, 2: all stickers of the job */
			'jobRowDone'      => __( 'Print job %1$s: all %2$d printed fine', 'recordtoko' ),
			'jobHint'         => __( 'Paper or ink ran out? Tap the last sticker that came out right.', 'recordtoko' ),
			/* translators: 1: stickers that came out right, 2: all stickers of the job */
			'jobProgress'     => __( '%1$d of %2$d printed fine.', 'recordtoko' ),
			/* translators: %s: number of stickers, for example "45 stickers" */
			'jobDone'         => __( 'Everything printed fine (%s).', 'recordtoko' ),
			/* translators: 1: first sticker number, 2: last sticker number of this print */
			'printFromTo'     => __( 'Print no. %1$d–%2$d', 'recordtoko' ),
			/* translators: 1: the sticker number printing goes on from, 2: number of stickers, for example "22 stickers" */
			'continueFrom'    => __( 'Continue printing from no. %1$d (%2$s)', 'recordtoko' ),
			/* translators: %d: a sticker number in the print job */
			'upToFine'        => __( 'Everything up to no. %d printed fine', 'recordtoko' ),
			/* translators: %d: maximum number of stickers per print */
			'portionNote'     => __( 'At most %d stickers per print: the rest follows in the next one.', 'recordtoko' ),
			/* translators: 1: first sticker number, 2: last sticker number of this print */
			'rangeAsk'        => __( 'Did stickers %1$d–%2$d come out right? Then they are marked as printed.', 'recordtoko' ),
			/* translators: %d: a sticker number in the print job */
			'markedUpTo'      => __( 'Marked as printed up to no. %d', 'recordtoko' ),
			/* translators: %s: number of records, for example "2 records" */
			'jobGone'         => __( 'No longer in the shop, left out: %s', 'recordtoko' ),
			'jobRemove'       => __( 'Remove print job', 'recordtoko' ),
			'jobRemoveAsk'    => __( 'Remove this print job? It is not finished.', 'recordtoko' ),
			/* translators: 1: stickers of the last print job that came out right, 2: all its stickers */
			'jobReplaceAsk'   => __( 'The last print job is not finished (%1$d of %2$d printed fine). Start a new one?', 'recordtoko' ),
			'error'           => __( 'Something went wrong.', 'recordtoko' ),

			// Stickers: "Fetch now" (0.7.7).
			/* translators: a button: gets the records you just put on Discogs into the shop right now */
			'fetchNow'        => __( 'Fetch now', 'recordtoko' ),
			'fetching'        => __( 'Fetching…', 'recordtoko' ),
			/* translators: %d: number of records */
			'fetchedOne'      => _n( '%d new record fetched', '%d new records fetched', 1, 'recordtoko' ),
			/* translators: %d: number of records */
			'fetchedMany'     => _n( '%d new record fetched', '%d new records fetched', 2, 'recordtoko' ),
			'fetchNone'       => __( 'No new records', 'recordtoko' ),
			/* translators: %d: number of records still on Discogs only */
			'fetchMore'       => __( '%d still to come: fetch again.', 'recordtoko' ),
			/* translators: %d: number of records. "Sync tab" is RecordToko's own tab: use the same name as there. */
			'fetchFailed'     => __( '%d did not work: the log on the Sync tab says why.', 'recordtoko' ),
			'fetchTooNew'     => __( 'What you just put on Discogs follows in 2 minutes: fetch again then.', 'recordtoko' ),
			'fetchSettling'   => __( 'A record that just sold on Discogs waits until that sale is settled.', 'recordtoko' ),
			'fetchError'      => __( 'Discogs is not answering. Try again later.', 'recordtoko' ),
			'fetchRate'       => __( 'Discogs asks us to slow down. Try again in a few minutes.', 'recordtoko' ),
			'fetchBusy'       => __( 'The shop is already checking Discogs. Try again in a moment.', 'recordtoko' ),
			/* translators: %d: number of seconds */
			'fetchSoon'       => __( 'You can fetch again in %d seconds.', 'recordtoko' ),
			'fetchSlow'       => __( 'This takes longer than usual. Look again in a few minutes.', 'recordtoko' ),
			/* translators: "Settings tab" is RecordToko's own tab: use the same name as there. */
			'fetchRefused'    => __( "Discogs refuses the access token: see RecordToko's Settings tab.", 'recordtoko' ),
			/* translators: "Settings tab" is RecordToko's own tab: use the same name as there. */
			'fetchNoToken'    => __( "No Discogs access token yet: add one on RecordToko's Settings tab.", 'recordtoko' ),
			/* translators: the name of the setting and "Sync tab" are RecordToko's own: use the same names as there. */
			'fetchPullOff'    => __( "'Follow Discogs sales in the shop' is off: switch it on in RecordToko (Sync tab) first.", 'recordtoko' ),
			/* translators: "Sync tab" is RecordToko's own tab: use the same name as there. */
			'fetchAccount'    => __( "The Discogs token belongs to another account: decide on RecordToko's Sync tab first.", 'recordtoko' ),
			'fetchPractice'   => __( 'Practice mode for shop stock is on: no records are added to the shop.', 'recordtoko' ),
			/* translators: "Import tab" is RecordToko's own tab: use the same name as there. */
			'fetchNoImport'   => __( "Do one import on RecordToko's Import tab first.", 'recordtoko' ),
			'fetchImportRunning' => __( 'An import is running. Try again when it is done.', 'recordtoko' ),
			/* translators: "Sync tab" is RecordToko's own tab: use the same name as there. */
			'fetchBrake'      => __( "The last reconciliation hit the safety brake: look at RecordToko's Sync tab first.", 'recordtoko' ),

			// The live check (0.7.7): on the card.
			'chkChecking'     => __( 'Checking Discogs and the webshop…', 'recordtoko' ),
			'chkOk'           => __( 'Still for sale on Discogs and in the webshop', 'recordtoko' ),
			'chkOkShop'       => __( 'Still for sale in the webshop', 'recordtoko' ),
			/* translators: 1: time of day, 2: Discogs order number */
			'chkSoldAt'       => __( 'Sold on Discogs at %1$s (order %2$s) — do not hand it over yet', 'recordtoko' ),
			/* translators: %s: time of day */
			'chkSoldTime'     => __( 'Sold on Discogs at %s — do not hand it over yet', 'recordtoko' ),
			'chkSold'         => __( 'Sold on Discogs — do not hand it over yet', 'recordtoko' ),
			'chkSoldSub'      => __( 'The shop has not caught up yet: it reads new Discogs orders every few minutes.', 'recordtoko' ),
			'chkNoAutoBook'   => __( 'The shop does not take Discogs sales off by itself.', 'recordtoko' ),
			/* translators: %d: copies left to sell */
			'chkSplit'        => __( 'A copy was just sold on Discogs: keep one aside for that order. %d left to sell.', 'recordtoko' ),
			'chkSoldBooked'   => __( 'Sold on Discogs, already taken off here.', 'recordtoko' ),
			'chkSplitWaiting' => __( 'One copy sold on Discogs, already taken off here; the other copies are on a new Discogs listing that RecordToko is linking.', 'recordtoko' ),
			'chkSoldNotFound' => __( 'Sold on Discogs (no recent order found) — check the stock before you hand it over.', 'recordtoko' ),
			/* translators: 1: copies for sale on Discogs, 2: copies in stock in the shop */
			'chkFewer'        => __( 'On Discogs %1$d, in the shop %2$d', 'recordtoko' ),
			/* translators: %s: the status on Discogs, for example "Draft" */
			'chkOffline'      => __( 'Offline on Discogs (%s) — not sold there', 'recordtoko' ),
			/* translators: %s: the status on Discogs, for example "Draft" */
			'chkOfflineSoldOut' => __( 'Offline on Discogs (%s); your setting counts that as sold out — the daily check takes it out of the shop', 'recordtoko' ),
			/* translators: %s: the status on Discogs, for example "Suspended" */
			'chkBlocked'      => __( 'Not buyable on Discogs (%s)', 'recordtoko' ),
			'chkGone'         => __( 'No longer on Discogs — it may have sold elsewhere; check before you hand it over', 'recordtoko' ),
			/* translators: %s: the reason between brackets, for example "(no answer)" */
			'chkUnchecked'    => __( 'Discogs could not be checked %s. You can still sell; it is checked again when you tap Sold.', 'recordtoko' ),
			/* translators: why Discogs could not be checked */
			'whyNoConnection' => __( '(no connection)', 'recordtoko' ),
			/* translators: why Discogs could not be checked */
			'whyNoAnswer'     => __( '(no answer)', 'recordtoko' ),
			/* translators: why Discogs could not be checked */
			'whyBusy'         => __( '(busy, try again in a minute)', 'recordtoko' ),
			/* translators: why Discogs could not be checked */
			'whyToken'        => __( '(token refused, see Settings)', 'recordtoko' ),
			/* translators: why Discogs could not be checked */
			'whyPaused'       => __( '(RecordToko is paused)', 'recordtoko' ),
			/* translators: why Discogs could not be checked */
			'whyNoToken'      => __( '(no token)', 'recordtoko' ),
			/* translators: why Discogs could not be checked */
			'whyOff'          => __( '(switched off)', 'recordtoko' ),
			'chkPaying'       => __( 'A webshop customer is paying for this right now', 'recordtoko' ),
			'chkPaid'         => __( 'Paid in the webshop, stock not updated yet', 'recordtoko' ),
			'chkUnpaid'       => __( 'In an unpaid webshop order', 'recordtoko' ),
			/* translators: 1: order number, 2: time of day or date */
			'chkOrderLine'    => __( 'Order %1$s · %2$s', 'recordtoko' ),
			/* translators: %s: time of day or date */
			'chkSinceLine'    => __( 'Since %s', 'recordtoko' ),
			'chkWaitSub'      => __( 'Wait a few minutes, or choose who gets the record.', 'recordtoko' ),
			/* translators: 1: copies being paid for, 2: copies in stock */
			'chkHeldSome'     => __( '%1$d of %2$d copies are in a webshop checkout right now', 'recordtoko' ),
			/* translators: 1: time of day, 2: order number */
			'chkSoldWebshop'  => __( 'Sold in the webshop at %1$s (order %2$s)', 'recordtoko' ),
			/* translators: %s: time of day */
			'chkSoldWebshopTime' => __( 'Sold in the webshop at %s', 'recordtoko' ),
			'chkWebshopUnchecked' => __( 'Webshop could not be checked', 'recordtoko' ),
			'offlineNoCheck'  => __( 'Not checked on Discogs or in the webshop. If it was sold elsewhere meanwhile, Today shows it once sent.', 'recordtoko' ),

			// The live check: who gets the record?
			'stopTitle'       => __( 'Stop — not booked', 'recordtoko' ),
			'whoGets'         => __( 'Who gets the record?', 'recordtoko' ),
			'keepIt'          => __( 'Sell online', 'recordtoko' ),
			'sellAnyway'      => __( 'Sell to this customer', 'recordtoko' ),
			'keptToast'       => __( 'Not booked: the record is for the buyer online. Keep it aside.', 'recordtoko' ),
			'todoTitle'       => __( 'Booked. Still to do by hand:', 'recordtoko' ),
			/* translators: %s: Discogs order number. "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
			'todoDiscogs'     => __( 'Cancel Discogs order %s (Item Unavailable)', 'recordtoko' ),
			/* translators: "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
			'todoDiscogsNoNr' => __( 'Cancel the Discogs order of this record (Item Unavailable)', 'recordtoko' ),
			/* translators: %s: order number */
			'todoShop'        => __( 'Cancel or refund webshop order %s in WooCommerce', 'recordtoko' ),
			'todoShopNoNr'    => __( 'Cancel or refund the webshop order of this record in WooCommerce', 'recordtoko' ),
			'todoTell'        => __( 'Pass this on to whoever manages the shop.', 'recordtoko' ),

			// The live check: after the sale, and under Today.
			'resDouble'       => __( 'Booked, but sold twice', 'recordtoko' ),
			/* translators: %s: Discogs order number. "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
			'doubleDiscogs'   => __( 'Also sold on Discogs (order %s): cancel that order (Item Unavailable) and tell the buyer — or undo this sale if the record is still here.', 'recordtoko' ),
			/* translators: "Item Unavailable" is the reason Discogs offers when a seller cancels an order; keep it in English. */
			'doubleDiscogsNoNr' => __( 'Also sold on Discogs: cancel that order (Item Unavailable) and tell the buyer — or undo this sale if the record is still here.', 'recordtoko' ),
			'doubleShop'      => __( 'A webshop customer is buying it too: check that order and cancel or refund it.', 'recordtoko' ),
			/* translators: %s: order number */
			'doubleShopNr'    => __( 'A webshop customer is buying it too (order %s): check that order and cancel or refund it.', 'recordtoko' ),
			'resNotChecked'   => __( 'Discogs not checked', 'recordtoko' ),
			/* translators: %d: copies left to sell */
			'resLeftSplit'    => __( '%d left (one sold on Discogs)', 'recordtoko' ),
			/* translators: %s: the record */
			'conflictToast'   => __( 'Not booked: %s was just sold elsewhere — decide under Today', 'recordtoko' ),
			/* translators: %d: number of records */
			'doubleToast'     => __( 'Sent, but sold twice (%d) — see Today', 'recordtoko' ),
			'stDecide'        => __( 'not booked · sold elsewhere', 'recordtoko' ),
			'stKept'          => __( 'not booked · for the buyer online', 'recordtoko' ),
			'stDouble'        => __( 'sold twice', 'recordtoko' ),
			'decideHint'      => __( 'Who gets the record? The buyer online: nothing is booked here. The customer here: the sale is booked, and you cancel the other order.', 'recordtoko' ),
			/* translators: %d: number of records */
			'decideBanner'    => __( '%d to decide — see Today', 'recordtoko' ),
			/* translators: %d: number of records */
			'doubleBanner'    => __( '%d sold twice — see Today', 'recordtoko' ),
			'handled'         => __( 'Handled', 'recordtoko' ),
			/* translators: %s: time of day */
			'notSoldFairFirst' => __( 'This sale was first (%s).', 'recordtoko' ),
			/* translators: %s: time of day */
			'notSoldWebFirst' => __( 'Already sold in the webshop at %s, before this sale — sold twice', 'recordtoko' ),
			'notSoldDiscogs'  => __( 'Sold on Discogs meanwhile.', 'recordtoko' ),
			'notSoldFair'     => __( 'Already sold with another phone.', 'recordtoko' ),
		);
	}
}
