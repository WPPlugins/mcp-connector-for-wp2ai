<?php
/**
 * Handles local option storage for the plugin.
 *
 * The connector_secret is stored encrypted at rest using AES-256-CBC
 * with a key derived from WordPress AUTH_KEY + AUTH_SALT.
 * Even if wp_options is exposed, the secret is unreadable without wp-config.php.
 */
class WP2AI_Storage
{
    /**
     * Main option key.
     */
    const OPTION_KEY = 'wp2ai_connector_options';

    /**
     * Prefix added to encrypted values to distinguish them from plain text.
     * Used for transparent migration of existing installations.
     */
    const ENCRYPTED_PREFIX = 'enc1:';

    /**
     * Returns default option values.
     *
     * @return array<string, mixed>
     */
    public static function defaults()
    {
        return array(
            'connection_status'  => 'disconnected',
            'pairing_code'       => '',
            'pairing_state'      => '',
            'pairing_expires_at' => '',
            'connection_id'      => '',
            'connector_id'       => '',
            'connector_secret'   => '',
            'last_connected_at'  => '',
            'last_error'         => '',
        );
    }

    // ─── Encryption helpers ───────────────────────────────────────────────────

    /**
     * Derives a 32-byte encryption key from WordPress AUTH_KEY + AUTH_SALT.
     * Falls back to a site-specific value if constants are not defined.
     *
     * @return string 32-byte binary key.
     */
    private static function get_encryption_key()
    {
        $source  = defined( 'AUTH_KEY' )  ? AUTH_KEY  : 'wp2ai-fallback-key';
        $source .= defined( 'AUTH_SALT' ) ? AUTH_SALT : 'wp2ai-fallback-salt';

        return substr( hash( 'sha256', $source, true ), 0, 32 );
    }

    /**
     * Encrypts a plain-text string using AES-256-CBC.
     * Returns the encrypted value as "enc1:{base64(iv + ciphertext)}".
     * Returns an empty string if the input is empty.
     *
     * @param string $plain Plain-text value to encrypt.
     *
     * @return string Encrypted, prefixed, base64-encoded string.
     */
    public static function encrypt( $plain )
    {
        if ( '' === (string) $plain ) {
            return '';
        }

        $key = self::get_encryption_key();
        $iv  = random_bytes( 16 ); // 128-bit IV, unique per encryption

        $ciphertext = openssl_encrypt(
            (string) $plain,
            'AES-256-CBC',
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ( false === $ciphertext ) {
            // Encryption failed — store plain to avoid data loss (silent degradation)
            return (string) $plain;
        }

        return self::ENCRYPTED_PREFIX . base64_encode( $iv . $ciphertext );
    }

    /**
     * Decrypts an AES-256-CBC encrypted value produced by encrypt().
     * Transparently handles plain-text values (migration path for existing installs).
     * Returns an empty string if the input is empty.
     *
     * @param string $stored Stored value from wp_options.
     *
     * @return string Decrypted plain-text value.
     */
    public static function decrypt( $stored )
    {
        if ( '' === (string) $stored ) {
            return '';
        }

        // Not yet encrypted — transparent migration: return as-is
        if ( 0 !== strpos( (string) $stored, self::ENCRYPTED_PREFIX ) ) {
            return (string) $stored;
        }

        $encoded = substr( (string) $stored, strlen( self::ENCRYPTED_PREFIX ) );
        $decoded = base64_decode( $encoded, true );

        if ( false === $decoded || strlen( $decoded ) <= 16 ) {
            return '';
        }

        $key        = self::get_encryption_key();
        $iv         = substr( $decoded, 0, 16 );
        $ciphertext = substr( $decoded, 16 );

        $plain = openssl_decrypt(
            $ciphertext,
            'AES-256-CBC',
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        return false !== $plain ? $plain : '';
    }

    // ─── Option management ────────────────────────────────────────────────────

    /**
     * Ensures options exist with defaults.
     *
     * @return void
     */
    public static function ensure_defaults()
    {
        $options = get_option( self::OPTION_KEY, null );

        if ( null === $options ) {
            update_option( self::OPTION_KEY, self::defaults(), false );
            return;
        }

        if ( ! is_array( $options ) ) {
            $options = array();
        }

        $options = wp_parse_args( $options, self::defaults() );

        // Transparent migration: encrypt plain-text secret if not yet encrypted
        if ( isset( $options['connector_secret'] )
            && '' !== $options['connector_secret']
            && 0 !== strpos( $options['connector_secret'], self::ENCRYPTED_PREFIX )
        ) {
            $options['connector_secret'] = self::encrypt( $options['connector_secret'] );
            update_option( self::OPTION_KEY, $options, false );
            return;
        }

        update_option( self::OPTION_KEY, $options, false );
    }

    /**
     * Returns all options, with connector_secret decrypted.
     *
     * @return array<string, mixed>
     */
    public static function get_all()
    {
        $options = get_option( self::OPTION_KEY, array() );

        if ( ! is_array( $options ) ) {
            $options = array();
        }

        $options = wp_parse_args( $options, self::defaults() );

        // Always return the decrypted secret to calling code
        if ( isset( $options['connector_secret'] ) && '' !== $options['connector_secret'] ) {
            $options['connector_secret'] = self::decrypt( $options['connector_secret'] );
        }

        return $options;
    }

    /**
     * Returns one option value (connector_secret is automatically decrypted).
     *
     * @param string $key     Option key.
     * @param mixed  $default Default value.
     *
     * @return mixed
     */
    public static function get( $key, $default = '' )
    {
        $options = self::get_all();

        return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
    }

    /**
     * Persists all options, encrypting connector_secret before saving.
     *
     * @param array<string, mixed> $options Options to save.
     *
     * @return void
     */
    public static function save_all( $options )
    {
        // Encrypt the secret before persisting — always
        if ( isset( $options['connector_secret'] ) && '' !== $options['connector_secret'] ) {
            // Only encrypt if not already encrypted (avoids double-encryption)
            if ( 0 !== strpos( $options['connector_secret'], self::ENCRYPTED_PREFIX ) ) {
                $options['connector_secret'] = self::encrypt( $options['connector_secret'] );
            }
        }

        update_option( self::OPTION_KEY, $options, false );
    }

    /**
     * Stores pending pairing data.
     *
     * @param string $pairing_code Pairing code.
     * @param string $state        Pairing state.
     * @param string $expires_at   Expiration timestamp.
     *
     * @return void
     */
    public static function save_pairing( $pairing_code, $state, $expires_at )
    {
        $options                      = self::get_all();
        $options['pairing_code']       = sanitize_text_field( $pairing_code );
        $options['pairing_state']      = sanitize_text_field( $state );
        $options['pairing_expires_at'] = sanitize_text_field( $expires_at );
        $options['connection_status']  = 'pairing_pending';
        $options['last_error']         = '';
        self::save_all( $options );
    }

    /**
     * Stores a successful connection locally.
     * The connector_secret is encrypted before persistence via save_all().
     *
     * @param array<string, mixed> $data Connection payload.
     *
     * @return void
     */
    public static function save_connection( $data )
    {
        $options                      = self::get_all();
        $options['connection_id']      = isset( $data['connection_id'] )    ? sanitize_text_field( (string) $data['connection_id'] )    : '';
        $options['connector_id']       = isset( $data['connector_id'] )     ? sanitize_text_field( (string) $data['connector_id'] )     : '';
        $options['connector_secret']   = isset( $data['connector_secret'] ) ? sanitize_text_field( (string) $data['connector_secret'] ) : '';
        $options['connection_status']  = isset( $data['status'] )           ? sanitize_text_field( (string) $data['status'] )           : 'active';
        $options['pairing_code']       = '';
        $options['pairing_state']      = '';
        $options['pairing_expires_at'] = '';
        $options['last_connected_at']  = current_time( 'mysql', true );
        $options['last_error']         = '';
        self::save_all( $options ); // save_all() handles encryption
    }

    /**
     * Saves the latest error message.
     *
     * @param string $message Error message.
     *
     * @return void
     */
    public static function set_error( $message )
    {
        $options                = self::get_all();
        $options['last_error']  = sanitize_text_field( $message );
        self::save_all( $options );
    }

    /**
     * Option holding a revocation wp2ai has not confirmed yet: connector_id,
     * connector_secret_hash, attempts, next_at, last_error, requested_at. The
     * plain secret is never kept there.
     */
    const PENDING_REVOCATION_OPTION = 'wp2ai_pending_revocation';

    /**
     * Option set when a revocation was given up after REVOCATION_MAX_ATTEMPTS:
     * connector_id, given_up_at, last_error. Shown on the plugin page until the
     * site is connected again.
     */
    const UNCONFIRMED_REVOCATION_OPTION = 'wp2ai_revocation_unconfirmed';

    /**
     * Attempts, the first one included, before a revocation is given up.
     * Retries are spaced 5, 10, 20, 40, then 60 min: about 4 hours in all.
     */
    const REVOCATION_MAX_ATTEMPTS = 8;

    /**
     * Option holding a pairing exchange wp2ai answered with pending_ack and
     * this site has not acknowledged yet: exchange_id, connector_id, the new
     * connector_secret (encrypted), ack_deadline (timestamp), attempts,
     * last_error, user_id. The new credentials become the connection only
     * once the acknowledgement is answered 200
     * (WP2AI_API::settle_pending_pairing()); until then the current
     * connection, if any, stays as it is.
     */
    const PENDING_PAIRING_OPTION = 'wp2ai_pending_pairing';

    /**
     * Resets connection and pairing state.
     *
     * Every disconnection goes through here — from the plugin page and from
     * wp2ai alike — so the sync state and the queued work of the connection
     * being ended are dropped here too: a later connection starts with none
     * of it.
     *
     * @return void
     */
    public static function reset_connection()
    {
        if ( class_exists( 'WP2AI_REST_API' ) ) {
            WP2AI_REST_API::clear_sync_state();
            WP2AI_REST_API::clear_connection_queues();
        }

        $options                      = self::get_all();
        $options['connection_status']  = 'disconnected';
        $options['pairing_code']       = '';
        $options['pairing_state']      = '';
        $options['pairing_expires_at'] = '';
        $options['connection_id']      = '';
        $options['connector_id']       = '';
        $options['connector_secret']   = '';
        $options['last_connected_at']  = '';
        $options['last_error']         = '';
        self::save_all( $options );
    }
}
