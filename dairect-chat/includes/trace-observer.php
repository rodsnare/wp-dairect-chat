<?php
/**
 * dAIrect Chat – Arize AX tracing (optional, best-effort).
 *
 * Sends OTLP/HTTP protobuf traces to Arize AX. Credentials live in wp-config.php
 * (or environment variables) and are never logged:
 *   define( 'DAIRECT_ARIZE_SPACE_ID', '...' );
 *   define( 'DAIRECT_ARIZE_API_KEY', '...' );
 *
 * The settings keys are still named phoenix_enabled / phoenix_project_name (from 2.0.x),
 * so sites that update keep their "tracing on" choice and project name.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'DAIRECT_ARIZE_DEFAULT_ENDPOINT' ) ) {
    define( 'DAIRECT_ARIZE_DEFAULT_ENDPOINT', 'https://otlp.arize.com/v1/traces' );
}

// ── Credentials ─────────────────────────────────────────────────────────────

/**
 * Read a secret from a wp-config constant, falling back to an environment variable.
 * All whitespace is stripped so a stray newline can't corrupt a request header.
 */
function dairect_trace_secret( string $name ): string {
    if ( defined( $name ) && (string) constant( $name ) !== '' ) {
        $val = (string) constant( $name );
    } else {
        $env = getenv( $name );
        $val = is_string( $env ) ? $env : '';
    }
    return (string) preg_replace( '/\s+/', '', $val );
}

function dairect_arize_get_space_id(): string {
    return dairect_trace_secret( 'DAIRECT_ARIZE_SPACE_ID' );
}

function dairect_arize_get_api_key(): string {
    return dairect_trace_secret( 'DAIRECT_ARIZE_API_KEY' );
}

function dairect_arize_get_endpoint(): string {
    if ( defined( 'DAIRECT_ARIZE_COLLECTOR_ENDPOINT' ) && DAIRECT_ARIZE_COLLECTOR_ENDPOINT !== '' ) {
        return rtrim( (string) DAIRECT_ARIZE_COLLECTOR_ENDPOINT, '/' );
    }
    return DAIRECT_ARIZE_DEFAULT_ENDPOINT;
}

/** True when both Arize AX credentials are set. */
function dairect_trace_credentials_ready(): bool {
    return dairect_arize_get_space_id() !== '' && dairect_arize_get_api_key() !== '';
}

/** Tracing is on in settings and the Arize AX credentials are set. */
function dairect_trace_is_enabled(): bool {
    $settings = dairect_chat_get_settings();
    return ( isset( $settings['phoenix_enabled'] ) ? (string) $settings['phoenix_enabled'] : '0' ) === '1'
        && dairect_trace_credentials_ready();
}

function dairect_trace_project_name(): string {
    $settings = dairect_chat_get_settings();
    $project  = sanitize_text_field( $settings['phoenix_project_name'] ?? 'dairect-chat' );
    return $project !== '' ? $project : 'dairect-chat';
}

/**
 * Arize AX endpoint and HTTP headers. AX takes the space ID and API key as the
 * `space_id` / `api_key` headers (no Bearer token).
 *
 * @return array{endpoint:string,headers:string[],secrets:string[]}
 */
function dairect_trace_target(): array {
    $space_id = dairect_arize_get_space_id();
    $api_key  = dairect_arize_get_api_key();
    return array(
        'endpoint' => dairect_arize_get_endpoint(),
        'headers'  => array(
            'Content-Type: application/x-protobuf',
            'Accept: */*',
            'Expect:',
            'space_id: ' . $space_id,
            'api_key: ' . $api_key,
            'User-Agent: dairect-chat/' . ( defined( 'DAIRECT_CHAT_VERSION' ) ? DAIRECT_CHAT_VERSION : '0' ),
        ),
        'secrets'  => array( $space_id, $api_key ),
    );
}

/** Remove the given secrets (and any space_id / api_key header value) from text before it is logged or shown. */
function dairect_trace_redact( $text, array $secrets ): string {
    $text = (string) $text;
    foreach ( $secrets as $s ) {
        $s = trim( (string) $s );
        if ( $s !== '' ) {
            $text = str_replace( $s, '[redacted]', $text );
        }
    }
    return (string) preg_replace( '/^((?:arize-)?(?:space[_-]id|api[_-]key):\s*)\S+/im', '$1[redacted]', $text );
}

// ── Minimal OTLP/Protobuf encoder ──────────────────────────────────────────
// Implements just enough of the protobuf wire format to encode
// an ExportTraceServiceRequest with a single LLM span.

function dairect_pb_varint( int $n ): string {
    if ( $n === 0 ) return "\x00";
    $out = '';
    while ( $n > 0 ) {
        $b   = $n & 0x7F;
        $n >>= 7;
        $out .= chr( $n > 0 ? ( $b | 0x80 ) : $b );
    }
    return $out;
}

// Wire type 2: length-delimited (strings, bytes, embedded messages)
function dairect_pb_ld( int $field, string $data ): string {
    return dairect_pb_varint( ( $field << 3 ) | 2 )
         . dairect_pb_varint( strlen( $data ) )
         . $data;
}

// String field — omit if empty
function dairect_pb_str( int $field, string $s ): string {
    return $s !== '' ? dairect_pb_ld( $field, $s ) : '';
}

// Varint field (wire type 0) — omit proto3 default (0)
function dairect_pb_vf( int $field, int $val ): string {
    return $val !== 0
        ? dairect_pb_varint( ( $field << 3 ) | 0 ) . dairect_pb_varint( $val )
        : '';
}

// Fixed 64-bit field (wire type 1, little-endian) — nanosecond timestamps
function dairect_pb_f64( int $field, int $val ): string {
    $lo = $val & 0xFFFFFFFF;
    $hi = ( $val >> 32 ) & 0xFFFFFFFF;
    return dairect_pb_varint( ( $field << 3 ) | 1 ) . pack( 'VV', $lo, $hi );
}

// KeyValue with a string AnyValue
function dairect_pb_kv_str( string $key, string $str_val ): string {
    $any_val = dairect_pb_ld( 1, $str_val ); // AnyValue.string_value = field 1
    return dairect_pb_ld( 1, $key )          // KeyValue.key = field 1
         . dairect_pb_ld( 2, $any_val );     // KeyValue.value = field 2
}

// KeyValue with an int AnyValue (AnyValue.int_value = field 3, int64 varint).
// Written explicitly even when 0 so a zero count is still a number, not missing.
function dairect_pb_kv_int( string $key, int $int_val ): string {
    $any_val = dairect_pb_varint( ( 3 << 3 ) | 0 ) . dairect_pb_varint( max( 0, $int_val ) );
    return dairect_pb_ld( 1, $key )
         . dairect_pb_ld( 2, $any_val );
}

// KeyValue with a bool AnyValue (AnyValue.bool_value = field 2, varint).
function dairect_pb_kv_bool( string $key, bool $bool_val ): string {
    $any_val = dairect_pb_varint( ( 2 << 3 ) | 0 ) . dairect_pb_varint( $bool_val ? 1 : 0 );
    return dairect_pb_ld( 1, $key )
         . dairect_pb_ld( 2, $any_val );
}

/** WordPress environment type (production, staging, development or local) for deployment.environment. */
function dairect_trace_environment(): string {
    return function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production';
}

/**
 * True when the current request comes from a logged-in user who can edit posts (site staff).
 * Only this yes/no is traced, never who the user is.
 */
function dairect_trace_is_staff(): bool {
    return function_exists( 'is_user_logged_in' ) && is_user_logged_in() && current_user_can( 'edit_posts' );
}

/**
 * Encode an OTLP ExportTraceServiceRequest as binary protobuf.
 *
 * @param string   $trace_id_hex  32-char lowercase hex (16 raw bytes)
 * @param string   $span_id_hex   16-char lowercase hex (8 raw bytes)
 * @param int      $start_ns      Start time, nanoseconds since epoch
 * @param int      $end_ns        End time, nanoseconds since epoch
 * @param string   $span_name     Span name (e.g. 'chat')
 * @param array    $kv_attrs      [['key'=>string,'value'=>string|int|bool,'type'=>'string'|'int'|'bool'], ...]
 *                                ('type' is optional; default 'string')
 * @param string   $project       Project name (openinference.project.name)
 * @param bool     $is_error      true → Status ERROR (code 2), false → OK (code 1)
 * @param string   $status_message Short machine-readable status message (error type only, never text)
 * @return string                 Binary protobuf payload
 */
function dairect_otlp_encode(
    string $trace_id_hex,
    string $span_id_hex,
    int    $start_ns,
    int    $end_ns,
    string $span_name,
    array  $kv_attrs,
    string $project,
    bool   $is_error = false,
    string $status_message = ''
): string {
    // Span attributes (field 9, repeated)
    $span_attrs = '';
    foreach ( $kv_attrs as $kv ) {
        $type = isset( $kv['type'] ) ? $kv['type'] : 'string';
        if ( $type === 'int' ) {
            $kv_bytes = dairect_pb_kv_int( (string) $kv['key'], (int) $kv['value'] );
        } elseif ( $type === 'bool' ) {
            $kv_bytes = dairect_pb_kv_bool( (string) $kv['key'], (bool) $kv['value'] );
        } else {
            $kv_bytes = dairect_pb_kv_str( (string) $kv['key'], (string) $kv['value'] );
        }
        $span_attrs .= dairect_pb_ld( 9, $kv_bytes );
    }

    // Status { message = field 2, code = field 3 } — OK = 1, ERROR = 2
    $status = dairect_pb_str( 2, $is_error ? $status_message : '' )
            . dairect_pb_vf( 3, $is_error ? 2 : 1 );

    // Span
    $span = dairect_pb_ld( 1, hex2bin( $trace_id_hex ) )  // trace_id (bytes, field 1)
          . dairect_pb_ld( 2, hex2bin( $span_id_hex ) )   // span_id  (bytes, field 2)
          . dairect_pb_str( 5, $span_name )                // name     (field 5)
          . dairect_pb_vf( 6, 1 )                          // kind = SPAN_KIND_INTERNAL (field 6)
          . dairect_pb_f64( 7, $start_ns )                 // start_time_unix_nano (field 7)
          . dairect_pb_f64( 8, $end_ns )                   // end_time_unix_nano   (field 8)
          . $span_attrs
          . dairect_pb_ld( 15, $status );                  // status (field 15)

    // InstrumentationScope { name=1, version=2 }
    $scope = dairect_pb_str( 1, 'dairect-chat' )
           . dairect_pb_str( 2, defined( 'DAIRECT_CHAT_VERSION' ) ? DAIRECT_CHAT_VERSION : '' );

    // ScopeSpans: field 1 = InstrumentationScope, field 2 = spans (repeated).
    // In both old and new OTLP protos, ResourceSpans.scope_spans is field 2.
    // Field 3 of ResourceSpans is schema_url (a string) in both versions — never a spans block.
    $scope_spans = dairect_pb_ld( 1, $scope ) . dairect_pb_ld( 2, $span );

    // Resource { attributes=1 (repeated) }
    $resource = dairect_pb_ld( 1, dairect_pb_kv_str( 'service.name', 'dairect-chat' ) )
              . dairect_pb_ld( 1, dairect_pb_kv_str( 'openinference.project.name', $project !== '' ? $project : 'dairect-chat' ) )
              . dairect_pb_ld( 1, dairect_pb_kv_str( 'deployment.environment', dairect_trace_environment() ) );

    // ResourceSpans { resource=1, scope_spans=2 }
    $resource_spans = dairect_pb_ld( 1, $resource )
                    . dairect_pb_ld( 2, $scope_spans );

    // ExportTraceServiceRequest { resource_spans=1 }
    return dairect_pb_ld( 1, $resource_spans );
}

/**
 * Build the span attributes for a chat turn.
 *
 * Success spans keep the shape spot-eval depends on (input.value, output.value,
 * llm.model_name, session.id, openinference.span.kind = LLM) plus numeric token counts.
 * Error spans carry only the error type and HTTP code — never prompt, reply or error text.
 */
function dairect_trace_build_attrs( array $data ): array {
    $is_error = ! empty( $data['error_type'] );

    // Clear click: CHAIN span with the session ID and staff flag only. No text, model or tokens.
    if ( ! empty( $data['session_cleared'] ) ) {
        $kv = array( array( 'key' => 'openinference.span.kind', 'value' => 'CHAIN' ) );
        if ( ! empty( $data['session_id'] ) ) {
            $kv[] = array( 'key' => 'session.id', 'value' => (string) $data['session_id'] );
        }
        if ( ! empty( $data['is_staff'] ) ) {
            $kv[] = array( 'key' => 'user.is_staff', 'value' => true, 'type' => 'bool' );
        }
        return $kv;
    }

    $kv = array(
        array( 'key' => 'openinference.span.kind', 'value' => 'LLM' ),
    );
    if ( ! $is_error ) {
        $kv[] = array( 'key' => 'input.value',  'value' => (string) ( $data['prompt']   ?? '' ) );
        $kv[] = array( 'key' => 'output.value', 'value' => (string) ( $data['response'] ?? '' ) );
    }
    // Bare model name (e.g. gemini-2.5-flash): the API call needs "models/", AX cost matching doesn't.
    $kv[] = array( 'key' => 'llm.model_name', 'value' => (string) preg_replace( '#^models/#', '', (string) ( $data['model_name'] ?? '' ) ) );
    $kv[] = array( 'key' => 'llm.provider',   'value' => 'google' );
    if ( ! empty( $data['session_id'] ) ) {
        $kv[] = array( 'key' => 'session.id', 'value' => (string) $data['session_id'] );
    }

    $token_map = array(
        'prompt_tokens'     => 'llm.token_count.prompt',
        'completion_tokens' => 'llm.token_count.completion',
        'total_tokens'      => 'llm.token_count.total',
    );
    foreach ( $token_map as $in => $attr ) {
        if ( isset( $data[ $in ] ) && $data[ $in ] !== null && is_numeric( $data[ $in ] ) ) {
            $kv[] = array( 'key' => $attr, 'value' => (int) $data[ $in ], 'type' => 'int' );
        }
    }

    if ( ! empty( $data['is_staff'] ) ) {
        $kv[] = array( 'key' => 'user.is_staff', 'value' => true, 'type' => 'bool' );
    }

    if ( $is_error ) {
        $kv[] = array( 'key' => 'error.type', 'value' => (string) $data['error_type'] );
        if ( ! empty( $data['http_status'] ) ) {
            $kv[] = array( 'key' => 'http.response.status_code', 'value' => (int) $data['http_status'], 'type' => 'int' );
        }
    }
    return $kv;
}

// ── Send a trace ────────────────────────────────────────────────────────────

/**
 * Queue one chat-turn span for Arize AX.
 *
 * $data keys: session_id, prompt, response, model_name, start_time, end_time (float seconds),
 *             prompt_tokens, completion_tokens, total_tokens (int|null),
 *             error_type (string, error spans only), http_status (int, error spans only),
 *             session_cleared (bool, Clear-click span only).
 * The staff flag is worked out here from the current request.
 */
function dairect_trace_send( array $data ): void {
    if ( ! dairect_trace_is_enabled() ) return;
    if ( ! function_exists( 'curl_init' ) ) return;

    $target      = dairect_trace_target();
    $project     = dairect_trace_project_name();

    try {
        $trace_id_hex = bin2hex( random_bytes( 16 ) );
        $span_id_hex  = bin2hex( random_bytes( 8 ) );
    } catch ( \Exception $e ) {
        dairect_debug_log( 'Tracing: failed to generate IDs: ' . $e->getMessage() );
        return;
    }

    $start_ns = isset( $data['start_time'] ) ? (int)( $data['start_time'] * 1e9 ) : (int)( microtime( true ) * 1e9 );
    $end_ns   = isset( $data['end_time'] )   ? (int)( $data['end_time']   * 1e9 ) : $start_ns;
    $is_error         = ! empty( $data['error_type'] );
    $data['is_staff'] = dairect_trace_is_staff();
    $span_name        = ! empty( $data['session_cleared'] ) ? 'session-cleared' : 'chat';

    $pb_body = dairect_otlp_encode(
        $trace_id_hex, $span_id_hex, $start_ns, $end_ns, $span_name,
        dairect_trace_build_attrs( $data ), $project,
        $is_error, $is_error ? (string) $data['error_type'] : ''
    );

    $endpoint = $target['endpoint'];
    $headers  = $target['headers'];
    $secrets  = $target['secrets'];
    $label    = 'Arize AX';

    dairect_debug_log( $label . ': queuing ' . ( $is_error ? 'error' : $span_name ) . ' span → ' . $endpoint );

    // Defer to PHP shutdown so the AJAX response reaches the browser first.
    // Use file_put_contents in the shutdown callback — dairect_debug_log() can't write
    // to debug.log after WordPress's error handler is cleaned up at shutdown.
    $debug    = defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG;
    $log_path = $debug && defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/debug.log' : '';
    register_shutdown_function( static function () use ( $pb_body, $endpoint, $headers, $secrets, $label, $log_path ) {
        // On PHP-FPM, hand the response to the browser before the trace POST, so tracing never
        // slows a chat reply or a Clear. The response is already complete by this point.
        if ( function_exists( 'fastcgi_finish_request' ) ) {
            fastcgi_finish_request();
        }
        $ch = curl_init( $endpoint );
        curl_setopt_array( $ch, array(
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_POSTFIELDS     => $pb_body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER     => $headers,
        ) );
        $body = curl_exec( $ch );
        $code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $err  = curl_error( $ch );
        curl_close( $ch );
        if ( $log_path !== '' ) {
            $body_str = ( is_string( $body ) && $body !== '' ) ? ' body: ' . substr( $body, 0, 200 ) : ' (empty body)';
            $msg = $err !== '' ? $label . ' live send cURL error: ' . $err : $label . ' live send → HTTP ' . $code . $body_str;
            @file_put_contents( $log_path, '[' . gmdate( 'd-M-Y H:i:s' ) . ' UTC] [dAIrect Chat] ' . dairect_trace_redact( $msg, $secrets ) . "\n", FILE_APPEND | LOCK_EX );
        }
    } );
}

/** Queue a session-cleared span for a Clear click. Best effort; never blocks the Clear. */
function dairect_trace_session_cleared( string $session_id ): void {
    $now = microtime( true );
    dairect_trace_send( array(
        'session_cleared' => true,
        'session_id'      => $session_id,
        'start_time'      => $now,
        'end_time'        => $now,
    ) );
}

