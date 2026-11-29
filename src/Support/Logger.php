<?php
/**
 * Logging.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Support;

defined( 'ABSPATH' ) || exit;

/**
 * PSR-3-shaped logger writing to a protected file in the uploads directory.
 *
 * Restaurant software fails at 7pm on a Friday. When a payment is declined,
 * a printer drops offline or an SMS never arrives, the owner needs a record
 * they can hand to support — not a silenced exception.
 */
final class Logger {

	public const EMERGENCY = 'emergency';
	public const ALERT     = 'alert';
	public const CRITICAL  = 'critical';
	public const ERROR     = 'error';
	public const WARNING   = 'warning';
	public const NOTICE    = 'notice';
	public const INFO      = 'info';
	public const DEBUG     = 'debug';

	/**
	 * Severity ranking; a lower number is more severe.
	 *
	 * @var array<string, int>
	 */
	private const SEVERITY = array(
		self::EMERGENCY => 0,
		self::ALERT     => 1,
		self::CRITICAL  => 2,
		self::ERROR     => 3,
		self::WARNING   => 4,
		self::NOTICE    => 5,
		self::INFO      => 6,
		self::DEBUG     => 7,
	);

	/**
	 * Resolved log directory, or null when it could not be created.
	 *
	 * @var string|null
	 */
	private ?string $directory = null;

	/**
	 * Whether directory resolution has been attempted.
	 *
	 * @var bool
	 */
	private bool $directory_resolved = false;

	/**
	 * Log an emergency: the system is unusable.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function emergency( string $message, array $context = array() ): void {
		$this->log( self::EMERGENCY, $message, $context );
	}

	/**
	 * Log an alert: action must be taken immediately.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function alert( string $message, array $context = array() ): void {
		$this->log( self::ALERT, $message, $context );
	}

	/**
	 * Log a critical condition.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function critical( string $message, array $context = array() ): void {
		$this->log( self::CRITICAL, $message, $context );
	}

	/**
	 * Log a runtime error.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( self::ERROR, $message, $context );
	}

	/**
	 * Log an exceptional occurrence that is not an error.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( self::WARNING, $message, $context );
	}

	/**
	 * Log a normal but significant event.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function notice( string $message, array $context = array() ): void {
		$this->log( self::NOTICE, $message, $context );
	}

	/**
	 * Log an interesting event.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( self::INFO, $message, $context );
	}

	/**
	 * Log detailed debug information.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function debug( string $message, array $context = array() ): void {
		$this->log( self::DEBUG, $message, $context );
	}

	/**
	 * Write a line to the log.
	 *
	 * @param string               $level   One of the class constants.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return void
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		if ( ! isset( self::SEVERITY[ $level ] ) ) {
			$level = self::INFO;
		}

		if ( self::SEVERITY[ $level ] > self::SEVERITY[ $this->threshold() ] ) {
			return;
		}

		$directory = $this->directory();

		if ( null === $directory ) {
			return;
		}

		$line = sprintf(
			'[%1$s] %2$s: %3$s%4$s%5$s',
			gmdate( 'Y-m-d H:i:s' ),
			strtoupper( $level ),
			$this->interpolate( $message, $context ),
			$context ? ' ' . $this->encode( $context ) : '',
			PHP_EOL
		);

		$file = $directory . 'projectsfile-' . gmdate( 'Y-m-d' ) . '-' . $this->file_hash() . '.log';

		/*
		 * Direct append: WP_Filesystem exposes no append mode, and this path
		 * runs on every order transition.
		 */
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Redact known-sensitive keys, then JSON-encode.
	 *
	 * Payment intents, license keys and API tokens routinely pass through
	 * logged context. They must never be readable in a log file a customer
	 * emails to support.
	 *
	 * @param array<string, mixed> $context Structured context.
	 * @return string
	 */
	private function encode( array $context ): string {
		$sensitive = array(
			'password',
			'pass',
			'pwd',
			'secret',
			'token',
			'api_key',
			'apikey',
			'auth_token',
			'license_key',
			'licence_key',
			'consumer_secret',
			'client_secret',
			'card',
			'cvc',
			'cvv',
			'card_number',
			'authorization',
		);

		array_walk_recursive(
			$context,
			static function ( &$value, $key ) use ( $sensitive ): void {
				if ( is_string( $key ) && in_array( strtolower( $key ), $sensitive, true ) ) {
					$value = '***redacted***';

					return;
				}

				if ( $value instanceof \DateTimeInterface ) {
					$value = $value->format( DATE_ATOM );

					return;
				}

				if ( is_object( $value ) ) {
					$value = '[object ' . get_class( $value ) . ']';
				}
			}
		);

		return (string) wp_json_encode( $context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	/**
	 * Replace `{placeholder}` tokens with scalar context values.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Structured context.
	 * @return string
	 */
	private function interpolate( string $message, array $context ): string {
		if ( ! str_contains( $message, '{' ) ) {
			return $message;
		}

		$replacements = array();

		foreach ( $context as $key => $value ) {
			if ( is_scalar( $value ) || null === $value ) {
				$replacements[ '{' . $key . '}' ] = (string) $value;
			}
		}

		return strtr( $message, $replacements );
	}

	/**
	 * The minimum severity that gets written.
	 *
	 * @return string
	 */
	private function threshold(): string {
		$default = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? self::DEBUG : self::NOTICE;

		/**
		 * Filter the minimum log level ProjectsFile Restaurant Ordering writes.
		 *
		 * @since 1.0.0
		 *
		 * @param string $level One of the ProjectsFile\Support\Logger constants.
		 */
		$level = (string) apply_filters( 'projectsfile_log_level', $default );

		return isset( self::SEVERITY[ $level ] ) ? $level : $default;
	}

	/**
	 * Resolve (and protect) the log directory.
	 *
	 * @return string|null Trailing-slashed path, or null when unavailable.
	 */
	private function directory(): ?string {
		if ( $this->directory_resolved ) {
			return $this->directory;
		}

		$this->directory_resolved = true;

		$uploads = wp_upload_dir( null, false );

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return null;
		}

		$directory = trailingslashit( $uploads['basedir'] ) . 'projectsfile-logs/';

		if ( ! wp_mkdir_p( $directory ) ) {
			return null;
		}

		// Block directory listing and direct file access on Apache, IIS and anything else.
		$this->protect( $directory . '.htaccess', "Order Deny,Allow\nDeny from all\n" );
		$this->protect( $directory . 'index.html', '' );
		$this->protect(
			$directory . 'web.config',
			'<configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' . "\n"
		);

		$this->directory = $directory;

		return $this->directory;
	}

	/**
	 * Write a guard file once.
	 *
	 * @param string $path     Absolute path.
	 * @param string $contents File contents.
	 * @return void
	 */
	private function protect( string $path, string $contents ): void {
		if ( file_exists( $path ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $path, $contents );
	}

	/**
	 * A per-site suffix so log filenames cannot be guessed from outside.
	 *
	 * @return string
	 */
	private function file_hash(): string {
		return substr( wp_hash( 'projectsfile-log-file' ), 0, 12 );
	}

	/**
	 * Delete log files older than the retention window.
	 *
	 * Wired to a daily cron by the installer.
	 *
	 * @param int $days Retention in days.
	 * @return int Number of files removed.
	 */
	public function prune( int $days = 30 ): int {
		$directory = $this->directory();

		if ( null === $directory ) {
			return 0;
		}

		$cutoff  = time() - ( max( 1, $days ) * DAY_IN_SECONDS );
		$removed = 0;

		foreach ( (array) glob( $directory . 'projectsfile-*.log' ) as $file ) {
			if ( ! is_string( $file ) || filemtime( $file ) > $cutoff ) {
				continue;
			}

			wp_delete_file( $file );

			if ( ! file_exists( $file ) ) {
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * List available log files, newest first.
	 *
	 * Powers the log viewer on the Status screen.
	 *
	 * @return array<int, array{name: string, path: string, size: int, modified: int}>
	 */
	public function files(): array {
		$directory = $this->directory();

		if ( null === $directory ) {
			return array();
		}

		$files = array();

		foreach ( (array) glob( $directory . 'projectsfile-*.log' ) as $file ) {
			if ( ! is_string( $file ) ) {
				continue;
			}

			$files[] = array(
				'name'     => basename( $file ),
				'path'     => $file,
				'size'     => (int) filesize( $file ),
				'modified' => (int) filemtime( $file ),
			);
		}

		usort( $files, static fn( array $a, array $b ): int => $b['modified'] <=> $a['modified'] );

		return $files;
	}
}
