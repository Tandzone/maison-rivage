<?php
require_once __DIR__ . '/booking-helpers.php';
use function MaisonRivage\active_rooms;
use function MaisonRivage\booking_create;
use function MaisonRivage\booking_form_key;
use function MaisonRivage\booking_table;
use function MaisonRivage\booking_transition;
use function MaisonRivage\booking_verify;
use function MaisonRivage\demo_mode_enabled;
use function MaisonRivage\event_change;
use function MaisonRivage\event_get;
use function MaisonRivage\refresh_demo_events;

global $wpdb;
$initial_user = get_current_user_id();
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
$suite_type = get_page_by_path( 'rooms/rivage-suite' )->ID;
$rooms = active_rooms( $suite_type );
$tz = new DateTimeZone( 'Indian/Antananarivo' );
$today = new DateTimeImmutable( 'today', $tz );
$past_date = $today->modify( '-3 days' )->format( 'Y-m-d' );
$future_date = $today->modify( '+40 days' )->format( 'Y-m-d' );
$events = array();
$bookings = array();
$error = null;

$filter = static function () {
    return array(
        'test-demo-suite'    => array( 'days' => 120, 'start' => '15:00', 'end' => '17:00' ),
        'test-demo-manual'   => array( 'days' => 121, 'start' => '18:00', 'end' => '19:30' ),
        'test-demo-cancel'   => array( 'days' => 122, 'start' => '17:00', 'end' => '18:00' ),
        'test-demo-upcoming' => array( 'days' => 123, 'start' => '16:00', 'end' => '17:00' ),
    );
};

try {
    rivage_booking_assert( demo_mode_enabled(), 'RIVAGE_DEMO_MODE should be enabled in local demo environment.' );
    rivage_booking_assert( 'daily' === wp_get_schedule( 'rivage_demo_events_tick' ), 'Daily WP-Cron hook rivage_demo_events_tick is not scheduled.' );

    wp_set_current_user( $admin->ID );
    foreach ( array( 'test-demo-suite', 'test-demo-manual', 'test-demo-cancel', 'test-demo-upcoming', 'test-demo-archive' ) as $slug ) {
        $id = wp_insert_post( array(
            'post_type'   => 'rivage_event',
            'post_status' => 'publish',
            'post_title'  => 'Demo cron fixture ' . $slug,
            'meta_input'  => array( '_rivage_seed_event' => $slug ),
        ), true );
        rivage_booking_assert( ! is_wp_error( $id ), 'Fixture event creation failed.' );
        $events[ $slug ] = $id;
    }

    // 1. Past suite event that should roll forward and dodge a confirmed booking on day +120.
    $res = event_change( $events['test-demo-suite'], 'schedule', array( 'start' => $past_date . 'T15:00', 'end' => $past_date . 'T17:00', 'venue' => 'suite', 'room_id' => $rooms[0]->ID ), 0 );
    rivage_booking_assert( ! is_wp_error( $res ), 'Past suite fixture schedule failed.' );

    // Confirm a 2-night booking blocking day +120 and +121 on rooms[0] (checkout +122 at 11:00).
    $b_input = rivage_test_input( $suite_type, 120 );
    $b = booking_create( $b_input, booking_form_key() );
    rivage_booking_assert( ! is_wp_error( $b ), 'Conflict booking fixture failed.' );
    $bookings[] = $b->id;
    booking_verify( rivage_test_token( $b->id ) );
    $confirmed = booking_transition( $b->id, 'confirm', $rooms[0]->ID );
    rivage_booking_assert( ! is_wp_error( $confirmed ), 'Conflict booking confirm failed.' );

    // 2. Past event marked as manually edited -> must NOT be moved.
    $res = event_change( $events['test-demo-manual'], 'schedule', array( 'start' => $past_date . 'T18:00', 'end' => $past_date . 'T19:30', 'venue' => 'hall', 'room_id' => 0 ), 0 );
    rivage_booking_assert( ! is_wp_error( $res ), 'Manual fixture schedule failed.' );
    update_post_meta( $events['test-demo-manual'], '_rivage_demo_manual_schedule', '1' );

    // 3. Cancelled event -> must NOT be revived.
    $res = event_change( $events['test-demo-cancel'], 'schedule', array( 'start' => $past_date . 'T17:00', 'end' => $past_date . 'T18:00', 'venue' => 'hall', 'room_id' => 0 ), 0 );
    rivage_booking_assert( ! is_wp_error( $res ), 'Cancel fixture schedule failed.' );
    $res = event_change( $events['test-demo-cancel'], 'cancel', array(), (int) $res->revision );
    rivage_booking_assert( ! is_wp_error( $res ), 'Cancel fixture cancel failed.' );

    // 4. Already upcoming event -> must NOT be moved.
    $res = event_change( $events['test-demo-upcoming'], 'schedule', array( 'start' => $future_date . 'T16:00', 'end' => $future_date . 'T17:00', 'venue' => 'hall', 'room_id' => 0 ), 0 );
    rivage_booking_assert( ! is_wp_error( $res ), 'Upcoming fixture schedule failed.' );
    $upcoming_before = $res->starts_at;

    // 5. Archive event not in specs -> must NOT be moved.
    $res = event_change( $events['test-demo-archive'], 'schedule', array( 'start' => $past_date . 'T15:00', 'end' => $past_date . 'T16:30', 'venue' => 'hall', 'room_id' => 0 ), 0 );
    rivage_booking_assert( ! is_wp_error( $res ), 'Archive fixture schedule failed.' );
    $archive_before = $res->starts_at;

    // Run as anonymous user (matching WP-Cron execution context).
    wp_set_current_user( 0 );
    add_filter( 'rivage_demo_event_specs', $filter );
    $count = refresh_demo_events();
    remove_filter( 'rivage_demo_event_specs', $filter );

    rivage_booking_assert( 1 === $count, 'Expected exactly 1 demo event refreshed, got ' . $count );

    $suite_after = event_get( $events['test-demo-suite'] );
    $expected_date = $today->modify( '+122 days' )->format( 'Y-m-d' );
    $actual_local = ( new DateTimeImmutable( $suite_after->starts_at, new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz )->format( 'Y-m-d\TH:i' );
    rivage_booking_assert( $expected_date . 'T15:00' === $actual_local, 'Suite event did not dodge booking to checkout day (+122); got ' . $actual_local );
    $occ = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . booking_table( 'occupancy' ) . " WHERE source_type='event' AND source_id=%d", $events['test-demo-suite'] ) );
    rivage_booking_assert( $occ && $occ->starts_at === $suite_after->occupied_from && $occ->ends_at === $suite_after->occupied_until, 'Suite occupancy not synchronized after demo refresh.' );

    rivage_booking_assert( strtotime( event_get( $events['test-demo-manual'] )->ends_at . ' UTC' ) < time(), 'Manually edited event was unexpectedly moved.' );
    rivage_booking_assert( 'cancelled' === event_get( $events['test-demo-cancel'] )->status, 'Cancelled event was unexpectedly revived.' );
    rivage_booking_assert( $upcoming_before === event_get( $events['test-demo-upcoming'] )->starts_at, 'Already upcoming event was unexpectedly moved.' );
    rivage_booking_assert( $archive_before === event_get( $events['test-demo-archive'] )->starts_at, 'Archive event was unexpectedly moved.' );
} catch ( Throwable $exception ) {
    $error = $exception->getMessage();
} finally {
    remove_filter( 'rivage_demo_event_specs', $filter );
    wp_set_current_user( $admin->ID );
    foreach ( $events as $id ) {
        wp_delete_post( $id, true );
        $wpdb->delete( booking_table( 'events' ), array( 'event_id' => $id ) );
    }
    rivage_test_cleanup( $bookings );
    wp_set_current_user( $initial_user );
}

if ( $error ) { WP_CLI::error( $error ); }
WP_CLI::success( 'Demo events WP-Cron checks passed: daily hook, anonymous cron execution, rolling future date, booking conflict avoidance, occupancy sync, manual/cancelled/upcoming/archive guards.' );
