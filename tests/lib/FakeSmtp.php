<?php

// phpcs:disable -- test helper; not shipped in the plugin release.

namespace WcfaTests\Lib;

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.NamingConventions.PrefixAllGlobals -- CLI test helper; not shipped in the plugin release.

/**
 * Spawns the minimal SMTP sink of `fake-smtp-server` in a child process.
 *
 * LocalWP's Mailpit rejects AUTH, and the Cloud credentials always carry a
 * user and a password, so the suite needs a server that accepts the login to
 * prove a message really travelled through the Cloud host.
 */
class FakeSmtp {

	/** @var resource|null */
	private $process = null;

	/** @var array<int,resource> */
	private $pipes = array();

	/** @var int Bound port. */
	private $port = 0;

	/** @var string File the DATA payload is written to. */
	private $file = '';

	private function __construct() {
	}

	/**
	 * Start the sink and return it, already listening.
	 *
	 * @return self
	 * @throws \RuntimeException When the child process cannot be started.
	 */
	public static function start(): self {
		$self       = new self();
		$self->file = (string) tempnam( sys_get_temp_dir(), 'wcfa-smtp-' );
		$script     = escapeshellarg( __DIR__ . '/fake-smtp-server' );
		$out        = escapeshellarg( $self->file );
		$cmd        = escapeshellarg( PHP_BINARY ) . " {$script} {$out}";

		$self->process = proc_open(
			$cmd,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$self->pipes
		);

		if ( ! is_resource( $self->process ) ) {
			throw new \RuntimeException( 'Cannot start the fake SMTP server.' );
		}

		stream_set_timeout( $self->pipes[1], 10 );
		$self->port = (int) trim( (string) fgets( $self->pipes[1] ) );

		if ( $self->port <= 0 ) {
			$self->stop();
			throw new \RuntimeException( 'The fake SMTP server did not report a port.' );
		}

		return $self;
	}

	/**
	 * Port the sink listens on (localhost).
	 *
	 * @return int
	 */
	public function port(): int {
		return $this->port;
	}

	/**
	 * Wait for the message the sink accepted.
	 *
	 * @param int $timeoutMs How long to wait.
	 * @return string Headers and body as received.
	 */
	public function waitForMessage( int $timeoutMs = 8000 ): string {
		$deadline = microtime( true ) + ( $timeoutMs / 1000 );

		do {
			clearstatcache( true, $this->file );

			if ( is_file( $this->file ) && filesize( $this->file ) > 0 ) {
				return (string) file_get_contents( $this->file );
			}

			usleep( 100000 );
		} while ( microtime( true ) < $deadline );

		return '';
	}

	/**
	 * Stop the child process and drop its temp file.
	 */
	public function stop(): void {
		if ( is_resource( $this->process ) ) {
			foreach ( $this->pipes as $pipe ) {
				if ( is_resource( $pipe ) ) {
					fclose( $pipe );
				}
			}

			proc_terminate( $this->process );
			proc_close( $this->process );
		}

		$this->process = null;
		$this->pipes   = array();

		if ( '' !== $this->file && is_file( $this->file ) ) {
			unlink( $this->file );
		}

		$this->file = '';
	}
}
