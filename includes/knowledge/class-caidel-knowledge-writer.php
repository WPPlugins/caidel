<?php
/**
 * Staging directory and archive writer for the knowledge export.
 *
 * Every dataset is streamed to a file in a temporary staging directory and
 * only zipped at the end, so large catalogues never have to be held in memory.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects export files on disk and packs them into a single archive.
 */
final class Caidel_Knowledge_Writer {

	/**
	 * Absolute path to the staging directory.
	 *
	 * @var string
	 */
	private $staging_dir;

	/**
	 * Row counts keyed by relative file path.
	 *
	 * @var array
	 */
	private $counts = array();

	/**
	 * Open stream handles keyed by relative file path.
	 *
	 * @var array
	 */
	private $handles = array();

	/**
	 * Create the staging directory.
	 *
	 * @throws RuntimeException When the staging directory cannot be created.
	 */
	public function __construct() {
		$base = trailingslashit( get_temp_dir() ) . 'caidel-knowledge-' . wp_generate_password( 12, false );

		if ( ! wp_mkdir_p( $base ) ) {
			throw new RuntimeException( 'Unable to create a temporary directory for the export.' );
		}

		$this->staging_dir = trailingslashit( $base );
	}

	/**
	 * Write a whole file at once.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @param string $contents      File contents.
	 * @param int    $count         Optional row/item count for the manifest.
	 */
	public function add_string( $relative_path, $contents, $count = null ) {
		$absolute = $this->prepare_path( $relative_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $absolute, $contents );

		if ( null !== $count ) {
			$this->counts[ $relative_path ] = (int) $count;
		}
	}

	/**
	 * Write a JSON file with stable, human readable formatting.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @param mixed  $data          Data to encode.
	 * @param int    $count         Optional item count for the manifest.
	 */
	public function add_json( $relative_path, $data, $count = null ) {
		$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

		$this->add_string( $relative_path, (string) wp_json_encode( $data, $flags ) . "\n", $count );
	}

	/**
	 * Open a CSV file and write its header row.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @param array  $headers       Column names.
	 */
	public function open_csv( $relative_path, array $headers ) {
		$handle = $this->open( $relative_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		fputcsv( $handle, $headers, ',', '"', '' );

		$this->counts[ $relative_path ] = 0;
	}

	/**
	 * Append a row to an open CSV file.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @param array  $row           Row values, ordered like the header.
	 */
	public function write_csv_row( $relative_path, array $row ) {
		$handle = $this->handles[ $relative_path ];

		foreach ( $row as $index => $value ) {
			$row[ $index ] = self::scalar( $value );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		fputcsv( $handle, $row, ',', '"', '' );

		$this->counts[ $relative_path ] = isset( $this->counts[ $relative_path ] ) ? $this->counts[ $relative_path ] + 1 : 1;
	}

	/**
	 * Append one JSON object to a JSON Lines file.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @param mixed  $data          Data to encode.
	 */
	public function write_jsonl( $relative_path, $data ) {
		$handle = isset( $this->handles[ $relative_path ] ) ? $this->handles[ $relative_path ] : $this->open( $relative_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $handle, (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );

		$this->counts[ $relative_path ] = isset( $this->counts[ $relative_path ] ) ? $this->counts[ $relative_path ] + 1 : 1;
	}

	/**
	 * Append raw text to a file, opening it on first use.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @param string $text          Text to append.
	 */
	public function append( $relative_path, $text ) {
		$handle = isset( $this->handles[ $relative_path ] ) ? $this->handles[ $relative_path ] : $this->open( $relative_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $handle, $text );
	}

	/**
	 * Record a count for a dataset without writing to it.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @param int    $count         Item count.
	 */
	public function set_count( $relative_path, $count ) {
		$this->counts[ $relative_path ] = (int) $count;
	}

	/**
	 * Whether a file has been created in the staging directory.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @return bool
	 */
	public function has( $relative_path ) {
		return isset( $this->handles[ $relative_path ] ) || file_exists( $this->staging_dir . $relative_path );
	}

	/**
	 * Close every open handle.
	 */
	public function close_all() {
		foreach ( $this->handles as $handle ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		$this->handles = array();
	}

	/**
	 * Row counts collected while writing, keyed by relative path.
	 *
	 * @return array
	 */
	public function get_counts() {
		return $this->counts;
	}

	/**
	 * Describe every staged file for the manifest.
	 *
	 * @return array
	 */
	public function get_file_index() {
		$this->close_all();

		$files = array();

		foreach ( $this->list_files() as $absolute ) {
			$relative = substr( $absolute, strlen( $this->staging_dir ) );

			$files[] = array(
				'path'  => $relative,
				'bytes' => (int) filesize( $absolute ),
				'rows'  => isset( $this->counts[ $relative ] ) ? $this->counts[ $relative ] : null,
			);
		}

		usort(
			$files,
			static function ( $a, $b ) {
				return strcmp( $a['path'], $b['path'] );
			}
		);

		return $files;
	}

	/**
	 * Pack the staging directory into a zip archive.
	 *
	 * @param string $archive_name Archive file name.
	 * @return string Absolute path to the archive.
	 * @throws RuntimeException When ZipArchive is unavailable or fails.
	 */
	public function build_archive( $archive_name ) {
		$this->close_all();

		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'The PHP zip extension (ZipArchive) is required to build the knowledge export.' );
		}

		$archive_path = $this->staging_dir . '../' . $archive_name;
		$zip          = new ZipArchive();

		if ( true !== $zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Unable to create the export archive.' );
		}

		foreach ( $this->list_files() as $absolute ) {
			$zip->addFile( $absolute, substr( $absolute, strlen( $this->staging_dir ) ) );
		}

		$zip->close();

		return $archive_path;
	}

	/**
	 * Remove the staging directory and everything in it.
	 */
	public function cleanup() {
		$this->close_all();

		foreach ( $this->list_files() as $absolute ) {
			wp_delete_file( $absolute );
		}

		foreach ( array_reverse( $this->list_directories() ) as $directory ) {
			$this->remove_directory( $directory );
		}

		$this->remove_directory( untrailingslashit( $this->staging_dir ) );
	}

	/**
	 * Remove a directory, but only once it is empty.
	 *
	 * @param string $directory Absolute directory path.
	 */
	private function remove_directory( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$remaining = glob( $directory . '/*' );

		if ( ! empty( $remaining ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $directory );
	}

	/**
	 * Open a write handle for a staged file.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @return resource
	 * @throws RuntimeException When the file cannot be opened.
	 */
	private function open( $relative_path ) {
		$absolute = $this->prepare_path( $relative_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $absolute, 'wb' );

		if ( ! $handle ) {
			throw new RuntimeException( 'Unable to write to the temporary export directory.' );
		}

		$this->handles[ $relative_path ] = $handle;

		return $handle;
	}

	/**
	 * Resolve a relative path inside the staging directory, creating parents.
	 *
	 * @param string $relative_path Path inside the archive.
	 * @return string
	 */
	private function prepare_path( $relative_path ) {
		$absolute  = $this->staging_dir . ltrim( $relative_path, '/' );
		$directory = dirname( $absolute );

		if ( ! is_dir( $directory ) ) {
			wp_mkdir_p( $directory );
		}

		return $absolute;
	}

	/**
	 * Every file currently staged.
	 *
	 * @return array
	 */
	private function list_files() {
		return $this->scan( untrailingslashit( $this->staging_dir ), false );
	}

	/**
	 * Every directory currently staged.
	 *
	 * @return array
	 */
	private function list_directories() {
		return $this->scan( untrailingslashit( $this->staging_dir ), true );
	}

	/**
	 * Recursively collect files or directories.
	 *
	 * @param string $directory       Directory to scan.
	 * @param bool   $want_directories Whether to collect directories instead of files.
	 * @return array
	 */
	private function scan( $directory, $want_directories ) {
		$found = array();
		$items = glob( $directory . '/*' );

		if ( ! is_array( $items ) ) {
			return $found;
		}

		foreach ( $items as $item ) {
			if ( is_dir( $item ) ) {
				if ( $want_directories ) {
					$found[] = $item;
				}

				$found = array_merge( $found, $this->scan( $item, $want_directories ) );
				continue;
			}

			if ( ! $want_directories ) {
				$found[] = $item;
			}
		}

		return $found;
	}

	/**
	 * Flatten a value for CSV output.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function scalar( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}

		if ( is_null( $value ) ) {
			return '';
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return (string) $value;
	}
}
