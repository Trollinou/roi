<?php
/**
 * Minimal PHPUnit TestCase fallback when vendor/phpunit is unavailable in local PHP 8.2 env.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace PHPUnit\Framework;

use RuntimeException;

if ( ! class_exists( TestCase::class ) ) {
	class AssertionFailedError extends RuntimeException {}

	class TestCase {
		protected function setUp(): void {}
		protected function tearDown(): void {}

		public function run_lifecycle_setup(): void {
			$this->setUp();
		}

		public function run_lifecycle_teardown(): void {
			$this->tearDown();
		}

		public static function assertSame( mixed $expected, mixed $actual, string $message = '' ): void {
			if ( $expected !== $actual ) {
				throw new AssertionFailedError(
					( '' !== $message ? $message . ' — ' : '' )
					. sprintf( 'Failed asserting that %s is identical to %s.', var_export( $actual, true ), var_export( $expected, true ) )
				);
			}
		}

		public static function assertEquals( mixed $expected, mixed $actual, string $message = '' ): void {
			if ( $expected != $actual ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
				throw new AssertionFailedError(
					( '' !== $message ? $message . ' — ' : '' )
					. sprintf( 'Failed asserting that %s equals %s.', var_export( $actual, true ), var_export( $expected, true ) )
				);
			}
		}

		public static function assertTrue( bool $condition, string $message = '' ): void {
			self::assertSame( true, $condition, $message );
		}

		public static function assertFalse( bool $condition, string $message = '' ): void {
			self::assertSame( false, $condition, $message );
		}

		public static function assertNull( mixed $actual, string $message = '' ): void {
			self::assertSame( null, $actual, $message );
		}

		public static function assertNotNull( mixed $actual, string $message = '' ): void {
			if ( null === $actual ) {
				throw new AssertionFailedError( '' !== $message ? $message : 'Failed asserting that value is not null.' );
			}
		}

		public static function assertNotEmpty( mixed $actual, string $message = '' ): void {
			if ( empty( $actual ) ) {
				throw new AssertionFailedError( '' !== $message ? $message : 'Failed asserting that value is not empty.' );
			}
		}

		public static function assertEmpty( mixed $actual, string $message = '' ): void {
			if ( ! empty( $actual ) ) {
				throw new AssertionFailedError( '' !== $message ? $message : 'Failed asserting that value is empty.' );
			}
		}

		/**
		 * @param mixed                  $needle
		 * @param iterable<mixed, mixed> $haystack
		 */
		public static function assertContains( mixed $needle, iterable $haystack, string $message = '' ): void {
			foreach ( $haystack as $item ) {
				if ( $item === $needle ) {
					return;
				}
			}
			throw new AssertionFailedError( '' !== $message ? $message : 'Failed asserting that iterable contains expected value.' );
		}

		/**
		 * @param mixed                  $needle
		 * @param iterable<mixed, mixed> $haystack
		 */
		public static function assertNotContains( mixed $needle, iterable $haystack, string $message = '' ): void {
			foreach ( $haystack as $item ) {
				if ( $item === $needle ) {
					throw new AssertionFailedError( '' !== $message ? $message : 'Failed asserting that iterable does not contain value.' );
				}
			}
		}

		/**
		 * @param int|string        $key
		 * @param array<mixed,mixed> $array
		 */
		public static function assertArrayHasKey( int|string $key, array $array, string $message = '' ): void {
			if ( ! array_key_exists( $key, $array ) ) {
				throw new AssertionFailedError( '' !== $message ? $message : sprintf( 'Failed asserting that array has key %s.', (string) $key ) );
			}
		}

		/**
		 * @param int|string        $key
		 * @param array<mixed,mixed> $array
		 */
		public static function assertArrayNotHasKey( int|string $key, array $array, string $message = '' ): void {
			if ( array_key_exists( $key, $array ) ) {
				throw new AssertionFailedError( '' !== $message ? $message : sprintf( 'Failed asserting that array does not have key %s.', (string) $key ) );
			}
		}

		/**
		 * @param array<mixed,mixed>|\Countable $haystack
		 */
		public static function assertCount( int $expectedCount, array|\Countable $haystack, string $message = '' ): void {
			$actual = count( $haystack );
			if ( $expectedCount !== $actual ) {
				throw new AssertionFailedError(
					( '' !== $message ? $message . ' — ' : '' )
					. sprintf( 'Failed asserting that count %d matches expected %d.', $actual, $expectedCount )
				);
			}
		}

		public static function assertStringContainsString( string $needle, string $haystack, string $message = '' ): void {
			if ( '' !== $needle && ! str_contains( $haystack, $needle ) ) {
				throw new AssertionFailedError( '' !== $message ? $message : sprintf( 'Failed asserting that "%s" contains "%s".', $haystack, $needle ) );
			}
		}

		public static function assertStringNotContainsString( string $needle, string $haystack, string $message = '' ): void {
			if ( '' !== $needle && str_contains( $haystack, $needle ) ) {
				throw new AssertionFailedError( '' !== $message ? $message : sprintf( 'Failed asserting that "%s" does not contain "%s".', $haystack, $needle ) );
			}
		}

		/**
		 * @param class-string $expected
		 */
		public static function assertInstanceOf( string $expected, mixed $actual, string $message = '' ): void {
			if ( ! ( $actual instanceof $expected ) ) {
				throw new AssertionFailedError( '' !== $message ? $message : sprintf( 'Failed asserting that value is an instance of %s.', $expected ) );
			}
		}

		public static function fail( string $message = '' ): never {
			throw new AssertionFailedError( '' !== $message ? $message : 'Test failed.' );
		}
	}
}
