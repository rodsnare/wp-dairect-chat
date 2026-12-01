<?php
/**
 * dAIrect Chat – Tracing settings section (Arize AX).
 * Enable toggle, project name and connection test.
 * Credentials live in wp-config.php:
 *   define('DAIRECT_ARIZE_SPACE_ID', '...');
 *   define('DAIRECT_ARIZE_API_KEY', '...');
 * The settings keys keep their 2.0.x names (phoenix_enabled, phoenix_project_name).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_init', function () {
    $page = 'dairect_chat_settings_page';

    add_settings_section(
        'dairect_trace_section',
        __( 'Tracing: Arize AX', 'dairect-chat' ),
        function () {
            echo '<p class="description">' .
                 esc_html__( 'Send LLM traces to Arize AX for evaluation and observability. Credentials are read from wp-config.php and never shown or logged.', 'dairect-chat' ) .
                 '</p>';
            if ( ! function_exists( 'dairect_trace_credentials_ready' ) ) {
                return;
            }
            $ok = dairect_trace_credentials_ready();
            echo '<p class="description" style="color:' . ( $ok ? '#00a32a' : '#d63638' ) . ';">' .
                 ( $ok ? '&#10003; ' : '&#10007; ' ) .
                 esc_html( $ok
                     ? __( 'DAIRECT_ARIZE_SPACE_ID and DAIRECT_ARIZE_API_KEY are configured.', 'dairect-chat' )
                     : __( "Add define('DAIRECT_ARIZE_SPACE_ID', 'your-space-id'); and define('DAIRECT_ARIZE_API_KEY', 'your-key'); to wp-config.php.", 'dairect-chat' ) ) .
                 '</p>';
        },
        $page
    );

    $get = function ( $key, $default = '' ) {
        $opts = (array) get_option( 'dairect_chat_settings', array() );
        return isset( $opts[ $key ] ) ? $opts[ $key ] : $default;
    };

    // Enable checkbox — disabled until the credentials are set
    add_settings_field(
        'phoenix_enabled',
        __( 'Enable Tracing', 'dairect-chat' ),
        function () use ( $get ) {
            $enabled = (string) $get( 'phoenix_enabled', '0' );
            $ready   = function_exists( 'dairect_trace_credentials_ready' ) && dairect_trace_credentials_ready();
            ?>
            <label>
                <input type="checkbox"
                       name="dairect_chat_settings[phoenix_enabled]"
                       value="1"
                       <?php checked( $enabled, '1' ); ?>
                       <?php disabled( ! $ready ); ?> />
                <?php echo esc_html__( 'Send traces to Arize AX.', 'dairect-chat' ); ?>
            </label>
            <?php if ( ! $ready ) : ?>
            <p class="description">
                <?php echo esc_html__( 'Configure the Arize AX credentials in wp-config.php to enable.', 'dairect-chat' ); ?>
            </p>
            <?php endif; ?>
            <?php
        },
        $page,
        'dairect_trace_section'
    );

    // Project name
    add_settings_field(
        'phoenix_project_name',
        __( 'Project Name', 'dairect-chat' ),
        function () use ( $get ) {
            $val = (string) $get( 'phoenix_project_name', 'dairect-chat' );
            echo '<input type="text" style="width:24rem" ' .
                 'name="dairect_chat_settings[phoenix_project_name]" value="' . esc_attr( $val ) . '" ' .
                 'placeholder="dairect-chat" />';
            echo '<p class="description">' .
                 esc_html__( 'Arize AX project the traces will appear under.', 'dairect-chat' ) .
                 '</p>';
        },
        $page,
        'dairect_trace_section'
    );

    // Connection test
    add_settings_field(
        'trace_test',
        __( 'Test Connection', 'dairect-chat' ),
        function () {
            $endpoint = function_exists( 'dairect_arize_get_endpoint' ) ? dairect_arize_get_endpoint() : '(endpoint not resolved)';
            ?>
            <button type="button" id="dairect-trace-test" class="button button-secondary">
                <?php echo esc_html__( 'Send Test Trace', 'dairect-chat' ); ?>
            </button>
            <span id="dairect-trace-test-status" style="margin-left:10px;font-family:monospace;"></span>
            <p class="description">
                <?php echo esc_html__( 'Endpoint: ', 'dairect-chat' ); ?>
                <code><?php echo esc_html( $endpoint ); ?></code>
            </p>
            <?php
        },
        $page,
        'dairect_trace_section'
    );
} );

/**
 * AJAX: send one test span to Arize AX and report the HTTP result.
 * Credentials are redacted from everything returned or logged.
 */
function dairect_ajax_test_trace() {
    check_ajax_referer( 'dairect_chat_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized', 403 );
    }
    if ( ! function_exists( 'dairect_trace_target' ) ) {
        wp_send_json_error( 'Tracing functions not loaded.' );
    }

    $endpoint = dairect_arize_get_endpoint();
    $project  = dairect_trace_project_name();
    $base     = array( 'endpoint' => $endpoint, 'project' => $project );

    if ( ! dairect_trace_credentials_ready() ) {
        wp_send_json( $base + array( 'success' => false, 'message' => 'DAIRECT_ARIZE_SPACE_ID and DAIRECT_ARIZE_API_KEY must both be set in wp-config.php.' ) );
    }
    if ( ! function_exists( 'curl_init' ) ) {
        wp_send_json( $base + array( 'success' => false, 'message' => 'cURL is not available on this host.' ) );
    }

    $target = dairect_trace_target();
    $now_ns = (int) ( microtime( true ) * 1e9 );
    $body   = dairect_otlp_encode(
        bin2hex( random_bytes( 16 ) ), bin2hex( random_bytes( 8 ) ), $now_ns, $now_ns,
        'dairect-connection-test',
        array(
            array( 'key' => 'openinference.span.kind', 'value' => 'LLM' ),
            array( 'key' => 'input.value',  'value' => 'connection test' ),
            array( 'key' => 'output.value', 'value' => 'ok' ),
        ),
        $project
    );

    $ch = curl_init( $target['endpoint'] );
    curl_setopt_array( $ch, array(
        CURLOPT_CUSTOMREQUEST  => 'POST',
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        CURLOPT_HTTPHEADER     => $target['headers'],
    ) );
    $resp = curl_exec( $ch );
    $code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    $err  = curl_error( $ch );
    curl_close( $ch );

    $secrets = $target['secrets'];
    if ( $err !== '' ) {
        wp_send_json( $base + array( 'success' => false, 'message' => 'Connection error: ' . dairect_trace_redact( $err, $secrets ) ) );
    }
    $resp_text = ( is_string( $resp ) && $resp !== '' ) ? dairect_trace_redact( substr( $resp, 0, 300 ), $secrets ) : '';
    if ( function_exists( 'dairect_debug_log' ) ) {
        dairect_debug_log( 'dAIrect Arize AX test → HTTP ' . $code . ( $resp_text !== '' ? ': ' . $resp_text : '' ) );
    }
    wp_send_json( $base + array(
        'success' => ( $code >= 200 && $code < 300 ),
        'status'  => $code,
        'body'    => $resp_text,
    ) );
}
add_action( 'wp_ajax_dairect_test_trace', 'dairect_ajax_test_trace' );

add_action( 'admin_enqueue_scripts', function ( $hook_suffix ) {
    if ( 'tools_page_dairect-chat' !== $hook_suffix ) {
        return;
    }
    wp_localize_script(
        'jquery',
        'DairectTraceTest',
        array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'dairect_chat_nonce' ),
        )
    );
    $js = <<<'ENDJS'
document.addEventListener('DOMContentLoaded', function() {
    var btn    = document.getElementById('dairect-trace-test');
    var status = document.getElementById('dairect-trace-test-status');
    if (!btn || !status) return;
    btn.addEventListener('click', function() {
        btn.disabled = true;
        status.style.color = '#2271b1';
        status.textContent = 'Sending test trace…';
        var params = new URLSearchParams();
        params.set('action', 'dairect_test_trace');
        params.set('nonce', DairectTraceTest.nonce);
        fetch(DairectTraceTest.ajaxUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params.toString()
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
            var text;
            if (data && data.status) {
                text = 'Arize AX → HTTP ' + data.status + (data.success ? ' ✓ (project: ' + data.project + ')' : ' ✗');
                if (!data.success && data.body) text += ' – ' + data.body;
            } else {
                text = (data && (data.message || data.data)) || 'No response';
            }
            status.style.color = (data && data.success) ? '#00a32a' : '#d63638';
            status.textContent = text;
        })
        .catch(function(err) {
            status.style.color = '#d63638';
            status.textContent = 'Network error: ' + err.message;
        })
        .finally(function() {
            btn.disabled = false;
        });
    });
});
ENDJS;
    wp_add_inline_script( 'jquery', $js );
} );
