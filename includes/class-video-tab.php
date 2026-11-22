<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Adds a "Listen" product tab that click-to-loads YouTube previews sourced
 * from the Discogs release's `videos` field (meta `_recordtoko_videos`,
 * written by RecordToko_WC_Product_Store::fill()).
 *
 * The tab prints img.youtube.com *image* thumbnails (loading="lazy") plus a
 * data-video-id attribute: the visitor's browser loads those images when the
 * tab's content is shown (in most themes when the visitor opens the tab).
 * The youtube-nocookie.com iframe is created by client-side JS, only on
 * click, so no YouTube player or embed loads before the visitor opts in.
 */
class RecordToko_Video_Tab {

    const META_KEY = '_recordtoko_videos';

    public static function init(): void {
        $self = new self();
        add_filter( 'woocommerce_product_tabs', array( $self, 'add_tab' ) );
    }

    /**
     * @param array $tabs
     * @return array
     */
    public function add_tab( array $tabs ): array {
        if ( '1' !== (string) get_option( 'recordtoko_listen_tab', '1' ) ) {
            return $tabs; // switched off in Settings; default stays on (the behaviour shops already have)
        }
        global $product;
        if ( ! $product instanceof WC_Product ) {
            return $tabs;
        }
        if ( empty( $this->get_playable_videos( $product->get_id() ) ) ) {
            return $tabs;
        }
        $tabs['recordtoko_listen'] = array(
            'title'    => __( 'Listen', 'recordtoko' ),
            'priority' => 25,
            'callback' => array( $this, 'render_tab' ),
        );
        return $tabs;
    }

    public function render_tab(): void {
        global $product;
        if ( ! $product instanceof WC_Product ) {
            return;
        }
        $videos = $this->get_playable_videos( $product->get_id() );

        echo '<div class="recordtoko-video-tab">';
        foreach ( $videos as $video ) {
            $id    = $video['id'];
            $title = $video['title'];
            printf(
                '<div class="recordtoko-video" data-video-id="%1$s">' .
                '<button type="button" class="recordtoko-video-play">' .
                '<img src="%2$s" alt="%3$s" loading="lazy" width="480" height="360" />' .
                '<span class="recordtoko-video-play-icon" aria-hidden="true"></span>' .
                '<span class="screen-reader-text">%4$s</span>' .
                '</button>' .
                ( '' !== $title ? '<p class="recordtoko-video-title">%5$s</p>' : '' ) .
                '</div>',
                esc_attr( $id ),
                esc_url( 'https://img.youtube.com/vi/' . $id . '/hqdefault.jpg' ),
                esc_attr( $title ),
                /* translators: %s: video title, used as the accessible label on the play button. */
                esc_html( '' !== $title ? sprintf( __( 'Play: %s', 'recordtoko' ), $title ) : __( 'Play video', 'recordtoko' ) ),
                esc_html( $title )
            );
        }
        echo '</div>';
        // Discogs API terms: "Data provided by Discogs" next to any Discogs data, linked to its page, no nofollow.
        $source = (string) $product->get_meta( '_recordtoko_discogs_url' );
        if ( '' !== $source ) {
            printf( '<p class="recordtoko-attribution">Data provided by <a href="%s">Discogs</a></p>', esc_url( $source ) );
        }

        $this->print_assets_once();
    }

    /**
     * Inline CSS + JS for the click-to-load behaviour. Printed at most once
     * per request (the tab callback can only run once per page anyway, but
     * this guards against WooCommerce theme overrides calling it twice).
     */
    private function print_assets_once(): void {
        static $printed = false;
        if ( $printed ) {
            return;
        }
        $printed = true;
        ?>
        <style>
        .recordtoko-video-tab { display: flex; flex-wrap: wrap; gap: 1em; }
        .recordtoko-video { position: relative; width: 100%; max-width: 480px; }
        .recordtoko-video-play { display: block; position: relative; width: 100%; padding: 0; border: 0; background: none; cursor: pointer; }
        .recordtoko-video-play img { display: block; width: 100%; height: auto; }
        .recordtoko-video-play-icon { position: absolute; top: 50%; left: 50%; width: 68px; height: 48px; margin: -24px 0 0 -34px; background: rgba(0,0,0,0.75); border-radius: 10px; }
        .recordtoko-video-play-icon::after { content: ""; position: absolute; top: 50%; left: 50%; margin: -10px 0 0 -6px; border-style: solid; border-width: 10px 0 10px 16px; border-color: transparent transparent transparent #fff; }
        .recordtoko-video iframe { width: 100%; height: 270px; border: 0; }
        .recordtoko-video-title { margin: 0.4em 0 0; font-size: 0.9em; }
        </style>
        <script>
        document.addEventListener( 'click', function ( event ) {
            var btn = event.target.closest( '.recordtoko-video-play' );
            if ( ! btn ) {
                return;
            }
            var wrap = btn.closest( '.recordtoko-video' );
            if ( ! wrap ) {
                return;
            }
            var id = wrap.getAttribute( 'data-video-id' );
            if ( ! id ) {
                return;
            }
            var iframe = document.createElement( 'iframe' );
            iframe.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent( id ) + '?autoplay=1';
            iframe.allow = 'autoplay; encrypted-media; picture-in-picture';
            iframe.allowFullscreen = true;
            iframe.title = 'YouTube video player';
            wrap.innerHTML = '';
            wrap.appendChild( iframe );
        } );
        </script>
        <?php
    }

    /**
     * @return array<int,array{uri:string,title:string}>
     */
    private function get_videos( int $product_id ): array {
        $raw = get_post_meta( $product_id, self::META_KEY, true );
        if ( ! is_string( $raw ) || '' === $raw ) {
            return array();
        }
        $decoded = json_decode( $raw, true );
        return is_array( $decoded ) ? $decoded : array();
    }

    /**
     * Stored videos, filtered down to the ones that actually yield a
     * playable YouTube ID and pre-parsed as such. Malformed/non-YouTube
     * entries (see parse_youtube_id()) are dropped here rather than in the
     * caller, so that a product whose videos are *all* unparseable is
     * correctly treated as having no videos at all — add_tab() checks this
     * (not the raw, unfiltered list) before deciding whether to show the
     * "Listen" tab, so an empty tab body never appears.
     *
     * @return array<int,array{id:string,title:string}>
     */
    private function get_playable_videos( int $product_id ): array {
        $out = array();
        foreach ( $this->get_videos( $product_id ) as $video ) {
            if ( ! is_array( $video ) ) {
                continue;
            }
            $id = self::parse_youtube_id( (string) ( $video['uri'] ?? '' ) );
            if ( '' === $id ) {
                continue;
            }
            $out[] = array( 'id' => $id, 'title' => (string) ( $video['title'] ?? '' ) );
        }
        return $out;
    }

    /**
     * Parses a YouTube video ID out of either the `watch?v=` or the
     * `youtu.be/` link form. Returns '' if the URI isn't recognisable as
     * either (e.g. a playlist link with no single video ID).
     *
     * Delegates to \RecordToko\ReleaseEnricher::parseYoutubeId() — the
     * pure-PHP core already validates the host with a strict, anchored
     * regex (see there for why); this class stays a thin WordPress-side
     * wrapper instead of keeping its own, looser copy of that check.
     */
    public static function parse_youtube_id( string $uri ): string {
        return \RecordToko\ReleaseEnricher::parseYoutubeId( $uri );
    }
}
