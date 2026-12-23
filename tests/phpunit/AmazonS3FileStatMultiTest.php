<?php

/*
	AWS extension for MediaWiki.

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation; either version 2 of the License, or
	(at your option) any later version.

	This program is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
	GNU General Public License for more details.
*/

/**
 * @file
 * Checks AmazonS3FileBackend::doGetFileStatMulti() without sending any requests to S3 so this can run in CI without
 * AWS access
 */

use Aws\CommandInterface;
use Aws\Exception\CredentialsException;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Wikimedia\TestingAccessWrapper;

/**
 * @group FileRepo
 * @group FileBackend
 * @group medium
 * @group TestsWithNoNeedForAwsCredentials
 * @covers AmazonS3FileBackend
 */
class AmazonS3FileStatMultiTest extends MediaWikiIntegrationTestCase {

	private const ROOT = 'mwstore://AmazonS3/test-container/';

	/**
	 * @var array Names of S3 objects that were requested.
	 */
	private $requestedKeys = [];

	/**
	 * @var int Number of requests that are currently in flight.
	 */
	private $inFlight = 0;

	/**
	 * @var int Highest value of $inFlight that was observed.
	 */
	private $maxInFlight = 0;

	/**
	 * @var array Errors to return, indexed by the name of S3 object.
	 */
	private $errors = [];

	/**
	 * @var array PHP warnings emitted by logException().
	 */
	private $warnings = [];

	/**
	 * @var string Modification time of all S3 objects in this test (should theoretically be TS_MW).
	 */
	private $mtime;

	protected function setUp(): void {
		parent::setUp();

		$this->mtime = wfTimestampNow();

		// Disregard anything set by previous tests
		$this->setMainCache( CACHE_HASH );

		// do not treat trigger_error() as a failure of the purpose of this test – since logException() calls this and
		// PHPUnit would treat this as a test fail, but in our instance it may not necessarily be
		set_error_handler( function ( $errno, $errstr ) {
			$this->warnings[] = $errstr;
			return true;
		}, E_USER_WARNING );
	}

	protected function tearDown(): void {
		restore_error_handler();
		parent::tearDown();
	}

	/**
	 * Mock getting AmazonS3FileBackend object with S3Client
	 * @param array $extraConfig
	 * @return AmazonS3FileBackend
	 */
	private function newBackend( array $extraConfig = [] ): AmazonS3FileBackend {
		$backend = new AmazonS3FileBackend( $extraConfig + [
			'name' => 'AmazonS3',
			'domainId' => 'test',
			'awsRegion' => 'us-east-1',
			'privateWiki' => false,
			'containerPaths' => [ 'test-test-container' => 'test-bucket' ]
		] );
		TestingAccessWrapper::newFromObject( $backend )->client = new S3Client( [
			'version' => '2006-03-01',
			'region' => 'us-east-1',
			'credentials' => [ 'key' => 'fake', 'secret' => 'fake' ],
			'retries' => 0,
			'handler' => $this->handleCommand( ... )
		] );
		return $backend;
	}

	/**
	 * Replacement for the HTTP handler of S3Client.
	 * @param CommandInterface $command
	 * @return Promise
	 */
	private function handleCommand( CommandInterface $command ): Promise {
		$this->assertSame( 'HeadObject', $command->getName() );
		$this->assertSame( 'test-bucket', $command['Bucket'] );

		$key = $command['Key'];
		$this->requestedKeys[] = $key;
		$this->maxInFlight = max( $this->maxInFlight, ++$this->inFlight );

		$promise = new Promise( function () use ( &$promise, $command, $key ) {
			$this->inFlight--;

			if ( isset( $this->errors[$key] ) ) {
				$promise->resolve( Create::rejectionFor( $this->errors[$key] ) );
			} elseif ( str_starts_with( $key, 'missing' ) ) {
				$promise->resolve( Create::rejectionFor( $this->newS3Exception( 404, 'NotFound' ) ) );
			} else {
				$promise->resolve( new Result( [
					'LastModified' => wfTimestamp( TS_RFC2822, $this->mtime ),
					'ContentLength' => strlen( $key ),
					'Metadata' => [ 'sha1base36' => "sha1-of-$key" ]
				] ) );
			}
		} );
		return $promise;
	}

	/**
	 * @param int|null $httpCode Null means "failed to connect".
	 * @param string|null $errorCode
	 * @return S3Exception
	 */
	private function newS3Exception( $httpCode, $errorCode = null ): S3Exception {
		return new S3Exception( 'Simulated error', new Aws\Command( 'HeadObject' ), [
			'code' => $errorCode,
			'connection_error' => $httpCode === null,
			'response' => $httpCode === null ? null : new Response( $httpCode )
		] );
	}

	/**
	 * @param AmazonS3FileBackend $backend
	 * @param array $filenames
	 * @param int $concurrency
	 * @return array Same as from doGetFileStatMulti(), but indexed by filename.
	 */
	private function statMulti( $backend, array $filenames, $concurrency = 50 ): array {
		$stats = TestingAccessWrapper::newFromObject( $backend )->doGetFileStatMulti( [
			'srcs' => array_map( static fn ( $name ) => self::ROOT . $name, $filenames ),
			'concurrency' => $concurrency
		] );

		$result = [];
		foreach ( $stats as $path => $stat ) {
			$result[substr( $path, strlen( self::ROOT ) )] = $stat;
		}
		return $result;
	}

	/**
	 * Expected stat array of an existing file.
	 * @param string $filename
	 * @return array
	 */
	private function expectedStat( $filename ): array {
		return [
			'mtime' => $this->mtime,
			'size' => strlen( $filename ),
			'etag' => null,
			'sha1' => "sha1-of-$filename"
		];
	}

	/**
	 * Check that results are matched to the correct files, and that they are cached.
	 */
	public function testExistingAndMissingFiles() {
		$filenames = [ 'a.png', 'missing1.png', 'longer-name.png', 'missing2.png' ];
		$expected = [
			'a.png' => $this->expectedStat( 'a.png' ),
			'missing1.png' => false,
			'longer-name.png' => $this->expectedStat( 'longer-name.png' ),
			'missing2.png' => false
		];

		$backend = $this->newBackend();
		$this->assertSame( $expected, $this->statMulti( $backend, $filenames ) );
		$this->assertSame( $filenames, $this->requestedKeys );

		// Only the file that is not yet in the cache should be requested.
		$this->requestedKeys = [];
		$stats = $this->statMulti( $backend, array_merge( $filenames, [ 'new.png' ] ) );
		$this->assertEquals( $expected + [ 'new.png' => $this->expectedStat( 'new.png' ) ], $stats );
		$this->assertSame( [ 'new.png' ], $this->requestedKeys );

		$this->requestedKeys = [];
		$wrapper = TestingAccessWrapper::newFromObject( $backend );
		$this->assertSame( $expected['a.png'], $wrapper->doGetFileStat( [ 'src' => self::ROOT . 'a.png' ] ) );
		$this->assertFalse( $wrapper->doGetFileStat( [ 'src' => self::ROOT . 'missing1.png' ] ) );
		$this->assertSame( [], $this->requestedKeys );
		$this->assertSame( [], $this->warnings, 'Missing files should not be reported as errors.' );
	}

	/**
	 * Check that an error affects only one file, and that it is not cached.
	 * @dataProvider provideErrors
	 */
	public function testError( $httpCode, $isS3Exception = true ) {
		$this->errors['broken.png'] = $isS3Exception ?
			$this->newS3Exception( $httpCode ) :
			new CredentialsException( 'Simulated error' );

		$backend = $this->newBackend();
		$filenames = [ 'before.png', 'broken.png', 'missing.png', 'after.png' ];
		$this->assertSame( [
			'before.png' => $this->expectedStat( 'before.png' ),
			'broken.png' => null,
			'missing.png' => false,
			'after.png' => $this->expectedStat( 'after.png' )
		], $this->statMulti( $backend, $filenames ) );
		$this->assertCount( $isS3Exception ? 1 : 0, $this->warnings );

		// test that it will work if the error goes away
		$this->errors = [];
		$this->requestedKeys = [];
		$stats = $this->statMulti( $backend, $filenames );
		$this->assertSame( $this->expectedStat( 'broken.png' ), $stats['broken.png'] );
		$this->assertSame( [ 'broken.png' ], $this->requestedKeys );
	}

	/**
	 * Provides datasets for testError().
	 * @return array
	 */
	public static function provideErrors(): array {
		return [
			'failed to connect' => [ null ],
			'HTTP 403' => [ 403 ],
			'HTTP 503' => [ 503 ],
			'not an S3Exception' => [ null, false ]
		];
	}

	/**
	 * Check a batch where requests have various HTTP status codes and complete out of order.
	 * Unlike other tests, this replaces only the HTTP layer, so that S3Client parses the responses.
	 */
	public function testMixedStatusCodes() {
		// Null means "failed to connect".
		$statusCodes = [
			'ok1.png' => 200,
			'forbidden.png' => 403,
			'missing1.png' => 404,
			'redirect.png' => 301,
			'error.png' => 500,
			'ok2.png' => 200,
			'offline.png' => null,
			'unavailable.png' => 503,
			'missing2.png' => 404,
			'ok3.png' => 200
		];
		$expected = [];
		foreach ( $statusCodes as $filename => $code ) {
			$expected[$filename] = match ( $code ) {
				200 => $this->expectedStat( $filename ),
				404 => false,
				default => null
			};
		}

		$pending = [];
		$httpHandler = function ( RequestInterface $request ) use ( &$pending, &$statusCodes ) {
			$filename = basename( $request->getUri()->getPath() );
			$this->requestedKeys[] = $filename;

			$promise = new Promise( static function () use ( &$pending ) {
				// Complete all requests that are in flight, starting with the most recent.
				while ( $pending ) {
					array_pop( $pending )();
				}
			} );
			$pending[] = function () use ( $promise, $request, $filename, &$statusCodes ) {
				$code = $statusCodes[$filename];
				$response = $code === null ? null : new Response( $code, $code === 200 ? [
					'Last-Modified' => wfTimestamp( TS_RFC2822, $this->mtime ),
					'Content-Length' => (string)strlen( $filename ),
					'x-amz-meta-sha1base36' => "sha1-of-$filename"
				] : [] );

				if ( $code !== null && $code < 400 ) {
					$promise->resolve( $response );
				} else {
					$promise->reject( [
						'exception' => new RuntimeException( 'Simulated error' ),
						'response' => $response,
						'connection_error' => $code === null
					] );
				}
			};
			return $promise;
		};

		$backend = $this->newBackend();
		TestingAccessWrapper::newFromObject( $backend )->client = new S3Client( [
			'version' => '2006-03-01',
			'region' => 'us-east-1',
			'credentials' => [ 'key' => 'fake', 'secret' => 'fake' ],
			'retries' => 0,
			'http_handler' => $httpHandler
		] );

		$stats = $this->statMulti( $backend, array_keys( $statusCodes ), 4 );
		$this->assertSame( $expected, $stats );
		$this->assertCount( 5, $this->warnings, 'Every error except 404 should be logged.' );

		// Only the files with unknown status should be checked again.
		$unknown = array_keys( $expected, null, true );
		$statusCodes = array_fill_keys( $unknown, 200 );
		$this->requestedKeys = [];
		$stats = $this->statMulti( $backend, array_keys( $expected ), 4 );
		$this->assertSame( $unknown, $this->requestedKeys );
		foreach ( $unknown as $filename ) {
			$expected[$filename] = $this->expectedStat( $filename );
		}
		$this->assertEquals( $expected, $stats );
	}

	/**
	 * Check that invalid paths don't cause a request and don't affect other files.
	 */
	public function testInvalidPath() {
		$tooLong = str_repeat( 'a', 1025 );
		$this->assertEquals( [
			$tooLong => null,
			'a.png' => $this->expectedStat( 'a.png' )
		], $this->statMulti( $this->newBackend(), [ $tooLong, 'a.png' ] ) );
		$this->assertSame( [ 'a.png' ], $this->requestedKeys );
	}

	/**
	 * Check that an empty list of files doesn't cause any requests.
	 */
	public function testNoFiles() {
		$this->assertSame( [], $this->statMulti( $this->newBackend(), [] ) );
		$this->assertSame( [], $this->requestedKeys );
	}

	/**
	 * Check that preloadFileStat() respects the configured number of parallel requests.
	 * @dataProvider provideConcurrency
	 */
	public function testConcurrency( array $config, $expectedMaxInFlight ) {
		$srcs = [];
		for ( $i = 0; $i < 60; $i++ ) {
			$srcs[] = self::ROOT . "$i.png";
		}

		$backend = $this->newBackend( $config );
		$this->assertTrue( $backend->preloadFileStat( [ 'srcs' => $srcs ] ) );
		$this->assertCount( 60, $this->requestedKeys );
		$this->assertSame( $expectedMaxInFlight, $this->maxInFlight );

		// Everything has been preloaded, no more requests should be needed
		$this->assertTrue( $backend->fileExists( [ 'src' => $srcs[59] ] ) );
		$this->assertCount( 60, $this->requestedKeys );
	}

	/**
	 * Provides datasets for testConcurrency().
	 */
	public static function provideConcurrency(): array {
		return [
			'default' => [ [], 50 ],
			'custom limit' => [ [ 'concurrency' => 4 ], 4 ],
			'disabled' => [ [ 'parallelize' => 'off' ], 1 ]
		];
	}
}
