<?php
namespace MaisonRivage;
defined( 'ABSPATH' ) || exit;

/** Opt-in demo mode via wp-config constant or environment variable. */
function demo_mode_enabled() {
    if ( defined( 'RIVAGE_DEMO_MODE' ) ) {
        return (bool) RIVAGE_DEMO_MODE;
    }
    $env = getenv( 'RIVAGE_DEMO_MODE' );
    return false !== $env && filter_var( $env, FILTER_VALIDATE_BOOLEAN );
}

/** Seeded upcoming demo events eligible for automatic rolling dates; archive stories are excluded. */
function demo_event_specs() {
    return apply_filters( 'rivage_demo_event_specs', array(
        'strings-and-sea-air'     => array( 'days' => 5, 'start' => '18:00', 'end' => '19:30' ),
        'craft-and-coastal-light' => array( 'days' => 12, 'start' => '15:00', 'end' => '17:00' ),
        'stories-in-the-hall'     => array( 'days' => 19, 'start' => '17:00', 'end' => '18:00' ),
    ) );
}

/** Roll past seeded demo events forward through the transactional schedule API. */
function refresh_demo_events( $force = false ) {
    if ( ! $force && ! demo_mode_enabled() ) {
        return 0;
    }
    $tz = new \DateTimeZone( 'Indian/Antananarivo' );
    $today = new \DateTimeImmutable( 'today', $tz );
    $now = time();
    $updated = 0;

    foreach ( demo_event_specs() as $slug => $spec ) {
        $ids = get_posts( array(
            'post_type'      => 'rivage_event',
            'post_status'    => 'publish',
            'numberposts'    => 1,
            'fields'         => 'ids',
            'meta_key'       => '_rivage_seed_event',
            'meta_value'     => $slug,
        ) );
        if ( ! $ids ) { continue; }
        $post_id = (int) $ids[0];
        if ( get_post_meta( $post_id, '_rivage_demo_manual_schedule', true ) ) { continue; }

        $row = event_get( $post_id );
        if ( ! $row || 'scheduled' !== $row->status || ! $row->ends_at ) { continue; }
        if ( strtotime( $row->ends_at . ' UTC' ) > $now ) { continue; }

        $venue = 'suite' === $row->venue ? 'suite' : 'hall';
        $room_id = 0;
        if ( 'suite' === $venue ) {
            $room_id = event_room_valid( (int) $row->room_id ) ? (int) $row->room_id : 0;
            if ( ! $room_id ) {
                $suite_page = get_page_by_path( 'rooms/rivage-suite' );
                $rooms = $suite_page ? active_rooms( $suite_page->ID ) : array();
                foreach ( $rooms as $candidate ) {
                    if ( event_room_valid( $candidate->ID ) ) { $room_id = (int) $candidate->ID; break; }
                }
            }
            if ( ! $room_id ) { continue; }
        }

        $revision = (int) $row->revision;
        for ( $offset = 0; $offset < 30; $offset++ ) {
            $date = $today->modify( sprintf( '+%d days', $spec['days'] + $offset ) )->format( 'Y-m-d' );
            $result = event_change(
                $post_id,
                'schedule',
                array( 'start' => $date . 'T' . $spec['start'], 'end' => $date . 'T' . $spec['end'], 'venue' => $venue, 'room_id' => $room_id ),
                $revision,
                true
            );
            if ( ! is_wp_error( $result ) ) {
                $updated++;
                break;
            }
            if ( 'conflict' !== $result->get_error_code() ) {
                break;
            }
        }
    }

    return $updated;
}

add_action( 'rivage_demo_events_tick', __NAMESPACE__ . '\\refresh_demo_events' );
add_action( 'init', static function () {
    if ( demo_mode_enabled() ) {
        if ( 'daily' !== wp_get_schedule( 'rivage_demo_events_tick' ) ) {
            wp_clear_scheduled_hook( 'rivage_demo_events_tick' );
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'rivage_demo_events_tick' );
        }
    } elseif ( wp_next_scheduled( 'rivage_demo_events_tick' ) ) {
        wp_clear_scheduled_hook( 'rivage_demo_events_tick' );
    }
} );
