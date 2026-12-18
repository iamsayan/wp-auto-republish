<?php
/**
 * AI usage journal: tokens, estimated cost and the monthly limit.
 *
 * Every AI request RevivePress sends is recorded with the provider, model,
 * feature and the tokens the provider reported, plus the number of images
 * an image request produced (image providers often report no tokens). Totals are kept per month
 * (the last 12) and the last 100 requests individually. Costs are only an
 * estimate from the prices entered on RevivePress → AI Tools; providers do not
 * report them.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\AI
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI;


use RevivePress\Engine\Lock;
use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;

/**
 * Usage journal.
 */
class Usage {

	use Hooker;

	/**
	 * Monthly totals option.
	 *
	 * @var string
	 */
	const OPTION = 'rvp_ai_usage';

	/**
	 * Recent requests option.
	 *
	 * @var string
	 */
	const LOG = 'rvp_ai_usage_log';

	/**
	 * Requests kept in the recent list.
	 *
	 * @var int
	 */
	const LOG_SIZE = 100;

	/**
	 * Months of totals kept.
	 *
	 * @var int
	 */
	const MONTHS = 12;

	/**
	 * Labels of the features that send requests.
	 *
	 * @return array feature => label
	 */
	public static function features() {
		return array(
			'titles'      => \__( 'Title ideas', 'wp-auto-republish' ),
			'note'        => \__( 'Update notes', 'wp-auto-republish' ),
			'captions'    => \__( 'Social captions', 'wp-auto-republish' ),
			'refresh'     => \__( 'AI refresh on republish', 'wp-auto-republish' ),
			'evergreen'   => \__( 'Evergreen selection', 'wp-auto-republish' ),
			'content'     => \__( 'Content refresh and fact-check', 'wp-auto-republish' ),
			'rule'        => \__( 'Build with AI', 'wp-auto-republish' ),
			'assistant'   => \__( 'Assistant', 'wp-auto-republish' ),
			'image'       => \__( 'Featured images', 'wp-auto-republish' ),
			'other'       => \__( 'Other', 'wp-auto-republish' ),
		);
	}

	/**
	 * Record one request from the provider's result.
	 *
	 * @param object $result  Core GenerativeAiResult.
	 * @param string $feature Feature key (see features()).
	 * @param int    $images  Images the request produced (since 2.1.1).
	 *
	 * @return void
	 */
	public static function record( $result, $feature, $images = 0 ) {
		if ( ! \is_object( $result ) || ! \method_exists( $result, 'getTokenUsage' ) ) {
			return;
		}

		try {
			$usage    = $result->getTokenUsage();
			$input    = (int) $usage->getPromptTokens();
			$output   = (int) $usage->getCompletionTokens();
			$provider = \method_exists( $result, 'getProviderMetadata' ) ? (string) $result->getProviderMetadata()->getId() : '';
			$model    = \method_exists( $result, 'getModelMetadata' ) ? (string) $result->getModelMetadata()->getId() : '';
		} catch ( \Throwable $e ) {
			return;
		}

		self::add( (string) $feature, $provider, $model, $input, $output, $images );
	}

	/**
	 * Add a request to the journal.
	 *
	 * @param string $feature  Feature key.
	 * @param string $provider Provider ID.
	 * @param string $model    Model ID.
	 * @param int    $input    Input (prompt) tokens.
	 * @param int    $output   Output (completion) tokens, thinking included.
	 * @param int    $images   Images generated (since 2.1.1).
	 *
	 * @return void
	 */
	public static function add( $feature, $provider, $model, $input, $output, $images = 0 ) {
		$feature = isset( self::features()[ $feature ] ) ? $feature : 'other';
		$input   = \max( 0, (int) $input );
		$output  = \max( 0, (int) $output );
		$images  = \max( 0, (int) $images );
		$model   = \substr( (string) \preg_replace( '/[^A-Za-z0-9._:\/@-]/', '', (string) $model ), 0, 120 );
		$provider = \substr( \sanitize_key( (string) $provider ), 0, 64 );
		$month   = \wp_date( 'Y-m' );

		// Requests finishing at the same time (two editors, a rule run in the
		// background) would each write back only their own increment: take
		// the lock, then read the stored totals afresh. If the lock stays busy
		// the request is still recorded, unlocked, rather than lost.
		$lock = '';
		for ( $try = 0; $try < 20 && '' === $lock; $try++ ) {
			$lock = Lock::acquire( 'rvp_lock_ai_usage', 10 );
			if ( '' === $lock ) {
				\usleep( 100000 );
			}
		}
		\wp_cache_delete( self::OPTION, 'options' );
		\wp_cache_delete( self::LOG, 'options' );

		$totals = self::totals();
		if ( ! isset( $totals[ $month ] ) ) {
			$totals[ $month ] = self::empty_month();
		}

		$row = &$totals[ $month ];
		self::bump( $row, $input, $output, $images );
		if ( ! isset( $row['features'][ $feature ] ) ) {
			$row['features'][ $feature ] = array( 'calls' => 0, 'input' => 0, 'output' => 0 );
		}
		self::bump( $row['features'][ $feature ], $input, $output, $images );

		$model_key = '' !== $provider ? $provider . ( '' !== $model ? ' / ' . $model : '' ) : ( '' !== $model ? $model : '?' );
		if ( ! isset( $row['models'][ $model_key ] ) ) {
			$row['models'][ $model_key ] = array( 'calls' => 0, 'input' => 0, 'output' => 0 );
		}
		self::bump( $row['models'][ $model_key ], $input, $output, $images );
		unset( $row );

		\krsort( $totals );
		$totals = \array_slice( $totals, 0, self::MONTHS, true );
		\update_option( self::OPTION, $totals, false );

		$log = self::recent();
		\array_unshift( $log, array(
			'time'     => \time(),
			'feature'  => $feature,
			'provider' => $provider,
			'model'    => $model,
			'input'    => $input,
			'output'   => $output,
			'images'   => $images,
			'user'     => \get_current_user_id(),
		) );
		\update_option( self::LOG, \array_slice( $log, 0, self::LOG_SIZE ), false );

		if ( '' !== $lock ) {
			Lock::release( 'rvp_lock_ai_usage', $lock );
		}
	}

	/**
	 * Monthly totals, newest first.
	 *
	 * @return array Y-m => {calls, input, output, images, features, models}
	 */
	public static function totals() {
		$totals = \get_option( self::OPTION, array() );

		return \is_array( $totals ) ? $totals : array();
	}

	/**
	 * Totals of one month (default: this month).
	 *
	 * @param string|null $month Y-m.
	 *
	 * @return array
	 */
	public static function month( $month = null ) {
		$month  = null === $month ? \wp_date( 'Y-m' ) : (string) $month;
		$totals = self::totals();

		return isset( $totals[ $month ] ) ? \array_merge( self::empty_month(), $totals[ $month ] ) : self::empty_month();
	}

	/**
	 * Recent requests, newest first.
	 *
	 * @return array[]
	 */
	public static function recent() {
		$log = \get_option( self::LOG, array() );

		return \is_array( $log ) ? $log : array();
	}

	/**
	 * Monthly token limit (0 = none).
	 *
	 * @return int
	 */
	public static function cap() {
		/**
		 * Filters the monthly AI token limit (0 = no limit).
		 *
		 * @since 2.1.1
		 *
		 * @param int $cap Limit from RevivePress → AI Tools.
		 */
		return \max( 0, (int) self::do_filter( 'ai/monthly_token_cap', (int) Settings::get( 'monthly_token_cap' ) ) );
	}

	/**
	 * Error when this month's tokens reached the limit, else true.
	 *
	 * @return true|\WP_Error
	 */
	public static function check_cap() {
		$cap = self::cap();
		if ( $cap < 1 ) {
			return true;
		}

		$month = self::month();
		if ( $month['input'] + $month['output'] < $cap ) {
			return true;
		}

		return new \WP_Error(
			'revivepress_ai_cap',
			\__( 'The monthly AI token limit is reached, so RevivePress sends no more AI requests this month. Raise it under RevivePress → AI Tools → Usage & Costs.', 'wp-auto-republish' ),
			array( 'status' => 429 )
		);
	}

	/**
	 * Estimated cost of a number of tokens, from the entered prices.
	 *
	 * @param int $input  Input tokens.
	 * @param int $output Output tokens.
	 *
	 * @return float|null Null when no price is entered.
	 */
	public static function cost( $input, $output ) {
		$in  = (string) Settings::get( 'price_input' );
		$out = (string) Settings::get( 'price_output' );
		if ( '' === $in && '' === $out ) {
			return null;
		}

		return ( (int) $input * (float) $in + (int) $output * (float) $out ) / 1000000;
	}

	/**
	 * Forget every recorded request.
	 *
	 * @return void
	 */
	public static function reset() {
		\delete_option( self::OPTION );
		\delete_option( self::LOG );
	}

	/**
	 * Zeroed month.
	 *
	 * @return array
	 */
	private static function empty_month() {
		return array(
			'calls'    => 0,
			'input'    => 0,
			'output'   => 0,
			'images'   => 0,
			'features' => array(),
			'models'   => array(),
		);
	}

	/**
	 * Add one request to a counter row.
	 *
	 * @param array $row    Row (by reference).
	 * @param int   $input  Input tokens.
	 * @param int   $output Output tokens.
	 * @param int   $images Images generated.
	 *
	 * @return void
	 */
	private static function bump( array &$row, $input, $output, $images = 0 ) {
		$row['calls']  = ( isset( $row['calls'] ) ? (int) $row['calls'] : 0 ) + 1;
		$row['input']  = ( isset( $row['input'] ) ? (int) $row['input'] : 0 ) + $input;
		$row['output'] = ( isset( $row['output'] ) ? (int) $row['output'] : 0 ) + $output;
		$row['images'] = ( isset( $row['images'] ) ? (int) $row['images'] : 0 ) + $images;
	}
}
