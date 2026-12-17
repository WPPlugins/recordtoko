<?php
/**
 * App shell for /scanner/. $config comes from RTFS_App::config().
 *
 * @var array $config
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$rtfs_lang = substr( (string) $config['locale'], 0, 2 );
?><!doctype html>
<html lang="<?php echo esc_attr( $rtfs_lang ? $rtfs_lang : 'en' ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="rtfs-app" content="<?php echo esc_attr( $config['version'] ); ?>">
<title><?php echo esc_html( $config['i18n']['appName'] ); ?></title>
<link rel="manifest" href="<?php echo esc_url( RTFS_App::base_path() . 'manifest.json' ); ?>">
<meta name="theme-color" content="#f2f2f7" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( $config['i18n']['appName'] ); ?>">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="apple-touch-icon" href="<?php echo esc_url( get_site_icon_url( 180 ) ? get_site_icon_url( 180 ) : RTFS_App::asset_url( 'icon-180.png' ) ); ?>">
<?php RTFS_App::print_assets( $config ); ?>
</head>
<body data-view="scan">
<header class="top">
	<h1 class="app-name"><?php echo esc_html( $config['i18n']['appName'] ); ?></h1>
	<span id="net" class="pill pill-off" hidden><?php echo esc_html( $config['i18n']['offline'] ); ?></span>
	<button id="pending" class="pill pill-wait" type="button" hidden></button>
	<button id="failed" class="pill pill-bad" type="button" hidden></button>
	<?php if ( count( $config['locales'] ) > 1 ) : ?>
	<span class="langs" role="group" aria-label="<?php echo esc_attr( $config['i18n']['language'] ); ?>">
		<?php foreach ( $config['locales'] as $rtfs_loc ) : ?>
		<button class="lang" type="button" lang="<?php echo esc_attr( str_replace( '_', '-', $rtfs_loc['code'] ) ); ?>" data-locale="<?php echo esc_attr( $rtfs_loc['code'] ); ?>" aria-pressed="<?php echo $rtfs_loc['code'] === $config['locale'] ? 'true' : 'false'; ?>"><?php echo esc_html( $rtfs_loc['label'] ); ?></button>
		<?php endforeach; ?>
	</span>
	<?php endif; ?>
	<button id="settings-open" class="gear" type="button" aria-label="<?php echo esc_attr( $config['i18n']['settings'] ); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill-rule="evenodd" d="M19.64 9.64 L22.35 10.22 L22.35 13.78 L19.64 14.36 L19.08 15.73 L20.57 18.06 L18.06 20.57 L15.73 19.08 L14.36 19.64 L13.78 22.35 L10.22 22.35 L9.64 19.64 L8.27 19.08 L5.94 20.57 L3.43 18.06 L4.92 15.73 L4.36 14.36 L1.65 13.78 L1.65 10.22 L4.36 9.64 L4.92 8.27 L3.43 5.94 L5.94 3.43 L8.27 4.92 L9.64 4.36 L10.22 1.65 L13.78 1.65 L14.36 4.36 L15.73 4.92 L18.06 3.43 L20.57 5.94 L19.08 8.27Z M12 8.6a3.4 3.4 0 1 0 0 6.8a3.4 3.4 0 1 0 0-6.8Z"/></svg></button>
</header>
<div id="banner" class="banner" role="status" hidden></div>
<main>
	<section id="view-scan" class="view" aria-label="<?php echo esc_attr( $config['i18n']['tabScan'] ); ?>">
		<div class="camera">
			<video id="video" playsinline muted autoplay></video>
			<div class="frame" aria-hidden="true"></div>
			<button id="start-camera" class="btn btn-primary camera-start" type="button" hidden><?php echo esc_html( $config['i18n']['startCamera'] ); ?></button>
			<p id="camera-msg" class="camera-msg"><?php echo esc_html( $config['i18n']['aim'] ); ?></p>
		</div>
		<div class="sale-bar">
			<span id="sale-count"></span>
			<button id="next-customer" class="btn" type="button"><?php echo esc_html( $config['i18n']['nextCustomer'] ); ?></button>
			<button id="to-search" class="btn" type="button"><?php echo esc_html( $config['i18n']['searchInstead'] ); ?></button>
		</div>
	</section>
	<section id="view-today" class="view" hidden aria-label="<?php echo esc_attr( $config['i18n']['tabToday'] ); ?>">
		<h2 class="large-title"><?php echo esc_html( $config['i18n']['tabToday'] ); ?></h2>
		<div id="today-list"></div>
	</section>
	<section id="view-search" class="view" hidden aria-label="<?php echo esc_attr( $config['i18n']['tabSearch'] ); ?>">
		<h2 class="large-title"><?php echo esc_html( $config['i18n']['tabSearch'] ); ?></h2>
		<div class="search-field">
			<input id="search-q" class="search" type="search" inputmode="search" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="<?php echo esc_attr( $config['i18n']['searchPlaceholder'] ); ?>">
			<button type="button" class="search-clear" data-for="search-q" aria-label="<?php echo esc_attr( $config['i18n']['clearSearch'] ); ?>" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m8.6 8.6 6.8 6.8m0-6.8-6.8 6.8"/></svg></button>
		</div>
		<p id="search-msg" class="muted"></p>
		<p id="search-sold" class="sold-hidden" hidden><span id="search-sold-text" class="muted"></span><button id="search-sold-show" class="btn btn-small" type="button"><?php echo esc_html( $config['i18n']['showSoldNow'] ); ?></button></p>
		<ul id="search-results" class="list"></ul>
		<div class="print-bar">
			<div id="search-queue-bar" class="queue-bar" role="group" aria-label="<?php echo esc_attr( $config['i18n']['queueTitle'] ); ?>" hidden>
				<span id="search-queue-count" class="queue-count"></span>
				<button id="search-queue-print" class="btn btn-small btn-primary" type="button"></button>
				<button id="search-queue-view" class="btn btn-small" type="button"><?php echo esc_html( $config['i18n']['view'] ); ?></button>
			</div>
		</div>
	</section>
	<section id="view-stickers" class="view" hidden aria-label="<?php echo esc_attr( $config['i18n']['tabStickers'] ); ?>">
		<div class="title-row">
			<h2 class="large-title"><?php echo esc_html( $config['i18n']['tabStickers'] ); ?></h2>
			<?php if ( $config['canFetch'] ) : ?>
				<button id="fetch-now" class="btn btn-small" type="button"><?php echo esc_html( $config['i18n']['fetchNow'] ); ?></button>
			<?php endif; ?>
		</div>
		<div class="search-field">
			<input id="sticker-q" class="search" type="search" inputmode="search" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="<?php echo esc_attr( $config['i18n']['searchPlaceholder'] ); ?>" aria-label="<?php echo esc_attr( $config['i18n']['tabSearch'] ); ?>">
			<button type="button" class="search-clear" data-for="sticker-q" aria-label="<?php echo esc_attr( $config['i18n']['clearSearch'] ); ?>" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m8.6 8.6 6.8 6.8m0-6.8-6.8 6.8"/></svg></button>
		</div>
		<div class="filters segmented" role="radiogroup">
			<button type="button" class="chip" data-format="LP"><?php echo esc_html( $config['i18n']['fLP'] ); ?></button>
			<button type="button" class="chip" data-format="single"><?php echo esc_html( $config['i18n']['fSingle'] ); ?></button>
			<button type="button" class="chip" data-format="other"><?php echo esc_html( $config['i18n']['fOther'] ); ?></button>
			<button type="button" class="chip" data-format="all"><?php echo esc_html( $config['i18n']['fAll'] ); ?></button>
		</div>
		<p class="group-label" id="since-label"><?php echo esc_html( $config['i18n']['sinceLabel'] ); ?></p>
		<div class="filters segmented" role="radiogroup" aria-labelledby="since-label">
			<button type="button" class="chip" role="radio" data-since=""><?php echo esc_html( $config['i18n']['sinceAny'] ); ?></button>
			<button type="button" class="chip" role="radio" data-since="hour"><?php echo esc_html( $config['i18n']['sinceHour'] ); ?></button>
			<button type="button" class="chip" role="radio" data-since="today"><?php echo esc_html( $config['i18n']['sinceToday'] ); ?></button>
			<button type="button" class="chip" role="radio" data-since="at"><?php echo esc_html( $config['i18n']['sinceAt'] ); ?></button>
		</div>
		<input id="since-at" class="since-at" type="datetime-local" aria-labelledby="since-label" hidden>
		<p id="since-info" class="since-info" hidden></p>
		<div id="per-record" hidden></div>
		<div class="switch-group">
			<label class="check switch-row"><span><?php echo esc_html( $config['i18n']['onlyMissing'] ); ?></span><input id="only-missing" class="switch" type="checkbox" role="switch" checked></label>
			<label id="changed-row" class="check switch-row" hidden><span><?php echo esc_html( $config['i18n']['onlyChanged'] ); ?> <span id="changed-count" class="count-badge"></span></span><input id="only-changed" class="switch" type="checkbox" role="switch"></label>
		</div>
		<div class="sticker-tools">
			<button id="select-all" class="btn" type="button"><?php echo esc_html( $config['i18n']['selectAll'] ); ?></button>
			<span id="sticker-count" class="muted"></span>
		</div>
		<button id="job-open" class="job-row" type="button" hidden></button>
		<ul id="sticker-list" class="list"></ul>
		<button id="load-more" class="btn btn-wide" type="button" hidden><?php echo esc_html( $config['i18n']['loadMore'] ); ?></button>
		<div class="print-bar">
			<div id="queue-bar" class="queue-bar" role="group" aria-label="<?php echo esc_attr( $config['i18n']['queueTitle'] ); ?>" hidden>
				<span id="queue-count" class="queue-count"></span>
				<button id="queue-view" class="btn btn-small" type="button"><?php echo esc_html( $config['i18n']['view'] ); ?></button>
				<button id="queue-print" class="btn btn-small btn-primary" type="button"><?php echo esc_html( $config['i18n']['print'] ); ?></button>
				<button id="queue-clear" class="btn btn-small" type="button"><?php echo esc_html( $config['i18n']['clear'] ); ?></button>
			</div>
			<button id="print-all" class="btn btn-primary" type="button" hidden></button>
		</div>
	</section>
</main>
<nav class="tabs" aria-label="<?php echo esc_attr( $config['i18n']['appName'] ); ?>">
	<p class="side-name" aria-hidden="true"><?php echo esc_html( $config['i18n']['appName'] ); ?></p>
	<button type="button" data-view="scan" class="tab"><svg class="tab-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8.5V6a2 2 0 0 1 2-2h2.5M15.5 4H18a2 2 0 0 1 2 2v2.5M20 15.5V18a2 2 0 0 1-2 2h-2.5M8.5 20H6a2 2 0 0 1-2-2v-2.5M7.5 12h9"/></svg><span><?php echo esc_html( $config['i18n']['tabScan'] ); ?></span></button>
	<button type="button" data-view="today" class="tab"><svg class="tab-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg><span><?php echo esc_html( $config['i18n']['tabToday'] ); ?></span></button>
	<button type="button" data-view="search" class="tab"><svg class="tab-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 4.5 4.5"/></svg><span><?php echo esc_html( $config['i18n']['tabSearch'] ); ?></span></button>
	<button type="button" data-view="stickers" class="tab"><svg class="tab-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 4h8.5L19 8.5V18a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z"/><path d="M14 4v3.5a1 1 0 0 0 1 1h4"/><path d="M8 13h3v3H8z"/></svg><span><?php echo esc_html( $config['i18n']['tabStickers'] ); ?></span></button>
</nav>
<div id="sheet" class="sheet" hidden>
	<div class="sheet-card" role="dialog" aria-modal="true" aria-labelledby="sheet-title">
		<div class="grabber" aria-hidden="true"></div>
		<div id="sheet-body"></div>
	</div>
</div>
<div id="toast" class="toast" role="alert" hidden></div>
</body>
</html>
