<?php
/** Simulate a WordPress editor publishing while the worker waits on NOVA. */
class Publication_Change_Server extends Contract_Test_Server {
    public $publish_if; public $stale_post = false;
    public function request( $url, $args ) {
        $reply = parent::request( $url, $args );
        if ( 'GET' === $args['method'] && $this->publish_if && ( $this->publish_if )() ) {
            $this->stale_post = true;
        }
        return $reply;
    }
}

// The worker still sees the cached draft until it refreshes this particular post.
function wp_cache_delete( $key, $group = '' ) {
    if ( 'posts' === $group && 77 === $key && ! empty( $GLOBALS['server']->stale_post ) ) {
        Contract_Test_Writer::$status = 'publish';
        $GLOBALS['server']->stale_post = false;
    }
    return true;
}

/** Run identical frozen delivery and journal checks for each execution account source. */
function publication_worker_fixture( array $connection, string $requested, string $existing, bool $demo = false ): array {
    Contract_Test_Writer::reset();
    Contract_Test_Writer::$status = $existing;
    Contract_Test_Writer::$context = null;
    $snapshot = nova_contract_fixture()['snapshot'];
    $snapshot['publication_status'] = $requested;
    if ( $demo ) { $snapshot['url'] = 'https://example.test/lorem-ipsum-demo-service/'; }
    $fixture = nova_contract_fixture( [ 'content' => $snapshot ] );
    $configuration = $fixture['configuration'];
    $configuration['local']['routing']['publication'] = 'draft' === $requested ? 'publish' : 'draft';
    $configuration['profile_digest'] = hash( 'sha256', json_encode( $configuration['local'] ) );
    $store = new Contract_Test_Store();
    $server = new Publication_Change_Server( $fixture );
    $GLOBALS['server'] = $server;
    $worker = new Nova_Bridge_Suite_Posting_Worker(
        $connection, $store, new Nova_Bridge_Suite_Posting_Client( $connection ),
        static function () use ( $configuration ) { return $configuration; }, 'Contract_Test_Writer',
        static function () use ( $configuration ) {
            return [ 'reference' => [ 'reference_type' => 'post', 'reference_id' => 77 ], 'routing' => $configuration['local']['routing'] ];
        }
    );
    return [ $fixture['job'], $store, $server, $worker ];
}

function check_rejected_publication( array $connection, string $requested, string $existing ): void {
    [ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, $requested, $existing );
    $result = $worker->process( $job );
    $events = array_map( static function ( $bytes ) { return json_decode( $bytes, true ); }, $server->posts );
    delivery_check( 'complete' === $result['state'] && [ 'received_complete', 'publication_failed' ] === array_column( $events, 'kind' )
        && 'publication_policy_unavailable' === $events[1]['reason'], "Report the rejected $requested request on $existing to NOVA." );
    delivery_check( null === Contract_Test_Writer::$context && ! Contract_Test_Writer::$apply && ! Contract_Test_Writer::$finish
        && true === $result['payload']['native_absence_proof']['no_native_commit'], 'Reject before native planning or mutation.' );
}

function check_worker_publication( array $connection ): void {
    $original_server = $GLOBALS['server'];
    foreach ( [ 'publish', 'draft' ] as $status ) {
        [ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, $status, 'publish', true );
        $demo = $worker->process( $job );
        delivery_check( 'complete' === $demo['state'] && 'publish' === $demo['payload']['result']['cms_post_status']
            && 1 === Contract_Test_Writer::$apply, 'A status-bearing demo retry preserves publication and reports the live result.' );
    }
    [ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, 'draft', 'publish' );
    $result = $worker->process( $job );
    $receipt = json_decode( $server->posts[1], true );
    delivery_check( 'complete' === $result['state'] && 'publication_succeeded' === $receipt['kind'] && 'publish' === $receipt['publication']['cms_status']
        && 1 === Contract_Test_Writer::$apply && 77 === Contract_Test_Writer::$context['live_update_id'], 'Report an approved live update as published.' );
    $history = array_column( array_reverse( $store->history ), null, 'phase' );
    Contract_Test_Writer::reset();
    Contract_Test_Writer::$status = 'draft';
    $blocked = $worker->process( delivery_resume( $history['applying'] ) );
    delivery_check( 'publication_intent_mismatch' === $blocked['last_error'] && ! Contract_Test_Writer::$apply && ! Contract_Test_Writer::$recover, 'Never republish a page taken offline before retry.' );
    foreach ( [ 'future', 'pending', 'private' ] as $existing ) {
        check_rejected_publication( $connection, 'draft', $existing );
    }
    foreach ( [ 'applying' => 0, 'committed' => 1 ] as $phase => $writes ) {
        [ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, 'draft', 'draft' );
        $server->publish_if = static fn() => $phase === ( $store->saved['phase'] ?? null );
        $held = $worker->process( $job );
        delivery_check( 'local_draft_required' === $held['last_error'] && $writes === Contract_Test_Writer::$apply
            && ! Contract_Test_Writer::$finish && 1 === count( $server->posts ),
            "Recheck the target after fetching authority in phase $phase before any further writes." );
    }
    foreach ( [ 'publish' => 'draft', 'draft' => 'publish' ] as $requested => $opposite ) {
        $conflict = 'draft' === $requested ? 'local_draft_required' : 'publication_intent_mismatch';
        // An editor can change the status between the native write and the final readback.
        [ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, $requested, $requested );
        Contract_Test_Writer::$verify_error = [ 'post_id' => 77, 'cms_post_status' => $opposite ];
        $changed = $worker->process( $job );
        delivery_check( 'blocked' === $changed['state'] && $conflict === $changed['last_error']
            && 1 === Contract_Test_Writer::$apply && 1 === count( $server->posts ),
            "A $requested delivery cannot report success when the verified status is $opposite." );

        [ $job, $store, $server, $worker ] = publication_worker_fixture( $connection, $requested, $requested );
        $complete = $worker->process( $job );
        $event = json_decode( end( $server->posts ), true );
        delivery_check( 'complete' === $complete['state'] && 1 === Contract_Test_Writer::$apply
            && $requested === Contract_Test_Writer::$context['desired_status'] && $connection['actor_user_id'] === Contract_Test_Writer::$context['actor_user_id']
            && 'publication_succeeded' === $event['kind'] && $requested === $event['publication']['cms_status'],
            "The $requested request overrides the opposite mapping without changing execution account." );

        // Simulate an interrupted plan from an earlier version that overrode the frozen status.
        $history = array_column( array_reverse( $store->history ), null, 'phase' );
        $stale = $history['applying'];
        $stale['payload']['context']['desired_status'] = $stale['payload']['plan']['context']['desired_status'] = $opposite;
        Contract_Test_Writer::reset();
        Contract_Test_Writer::$status = 'draft';
        $sent = $server->posts;
        $blocked = $worker->process( delivery_resume( $stale ) );
        delivery_check( 'blocked' === $blocked['state'] && $conflict === $blocked['last_error'] && ! Contract_Test_Writer::$recover && ! Contract_Test_Writer::$apply
            && $sent === $server->posts, "An old plan contradicting the $requested request cannot resume or report success." );

        if ( 'draft' !== $requested ) { continue; }
        Contract_Test_Writer::$recover_value = [ 'state' => 'not_committed', 'safe_to_apply' => true, 'no_native_commit' => true ];
        $server->publish_if = static fn() => 1 === Contract_Test_Writer::$recover;
        $held = $worker->process( delivery_resume( $history['applying'] ) );
        delivery_check( 'local_draft_required' === $held['last_error'] && 1 === Contract_Test_Writer::$recover
            && ! Contract_Test_Writer::$apply && ! Contract_Test_Writer::$finish && $sent === $server->posts,
            'A retry cannot apply if the draft went live during the authority check after recovery.' );
        $server->publish_if = null;
        Contract_Test_Writer::reset();
        foreach ( [ 'planned', 'applying', 'committed' ] as $phase ) {
            $blocked = $worker->process( delivery_resume( $history[$phase] ) );
            delivery_check( 'blocked' === $blocked['state'] && 'local_draft_required' === $blocked['last_error']
                && ! Contract_Test_Writer::$recover && ! Contract_Test_Writer::$apply && ! Contract_Test_Writer::$finish
                && $sent === $server->posts, "Do not touch a draft published by an editor before $phase resumes." );
        }
    }
    $GLOBALS['server'] = $original_server;
}
