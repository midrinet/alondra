<?php
/**
 * TieredPricingService Tests
 *
 * @package Midrinet\Alondra\Tests
 */

namespace Midrinet\Alondra\Tests\Services;

use Midrinet\Alondra\Application\Service\PreferencesService;
use Midrinet\Alondra\Application\Service\TieredPricingService;
use Midrinet\Alondra\Domain\Entity\Tier;
use Midrinet\Alondra\Domain\Entity\TieredPricing;
use Midrinet\Alondra\Domain\Repository\TieredPricingRepo;
use Midrinet\Alondra\Infrastructure\DI\Container;
use Midrinet\Alondra\Infrastructure\Migration\MigrationRunner;
use Midrinet\Alondra\Tests\Support\Container_Seam;
use WP_UnitTestCase;

require_once __DIR__ . '/../Support/trait-container-seam.php';

/**
 * Covers the reference price the tier table strikes through. A product may
 * already carry a native WooCommerce sale, and the shopper must see the full
 * saving against the original regular price rather than against the sale one.
 */
class TieredPricingServiceTest extends WP_UnitTestCase {

	use Container_Seam;

	/**
	 * Build a service whose repo matches one group with $tiers for any product.
	 *
	 * @param Tier ...$tiers Tiers of the group the repo should return.
	 * @return TieredPricingService
	 */
	private function make_service( Tier ...$tiers ) {
		$group = new TieredPricing( 1, 'Rule', 1, TieredPricing::STATUS_PUBLISH, '', $tiers );
		$repo  = $this->createStub( TieredPricingRepo::class );
		$repo->method( 'find_all_matching' )->willReturn( [ $group ] );
		$repo->method( 'find_matching' )->willReturn( $group );

		$migrations = $this->createStub( MigrationRunner::class );
		$migrations->method( 'is_applied' )->willReturn( true );

		// The service asks the container for both, so the stub has to answer by key rather than
		// hand the repo back for everything.
		$container = $this->createStub( Container::class );
		$container->method( 'get' )->willReturnMap(
			[
				[ TieredPricingRepo::class, $repo ],
				[ MigrationRunner::class, $migrations ],
				[ PreferencesService::class, new PreferencesService() ],
			]
		);

		$this->install_container( $container );

		return new TieredPricingService();
	}

	/**
	 * A product on native sale (regular 65, sale 55): the tier is struck through
	 * against 65, so the shopper sees the whole discount and not just the tier's
	 * share of it.
	 */
	public function test_tiers_carry_the_regular_price() {
		$tier  = new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 15 );
		$tiers = $this->make_service( $tier )->get_tiers( 1, 0, 55.0, 65.0 );

		$this->assertCount( 1, $tiers );
		$this->assertSame( 65.0, $tiers[0]->regular_price );
		$this->assertSame( 15.0, $tiers[0]->price );
	}

	/**
	 * Omitting the regular price keeps the active price as the reference, so
	 * callers that do not care about the strikethrough are unaffected.
	 */
	public function test_tiers_fall_back_to_the_active_price() {
		$tier  = new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 15 );
		$tiers = $this->make_service( $tier )->get_tiers( 1, 0, 55.0 );

		$this->assertSame( 55.0, $tiers[0]->regular_price );
	}

	/**
	 * The percent label sits next to the strikethrough, so it has to be derived from
	 * the same regular price. Against the active one a tier of 60 on a 65/55 sale
	 * yields 110, which the template renders as a negative "-10% off".
	 */
	public function test_percent_is_derived_from_the_regular_price() {
		$tier  = new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 60 );
		$tiers = $this->make_service( $tier )->get_tiers( 1, 0, 55.0, 65.0 );

		$this->assertSame( 93.0, $tiers[0]->percent );
		$this->assertSame( '7%', $tiers[0]->get_formatted_percent() );
	}

	/**
	 * A round discount can land a hair above its whole number in floating point (90% of 79 is
	 * 71.10000000000001, and 11 / 20 * 100 is 55.000000000000007), which must not cost the label a point.
	 *
	 * @dataProvider provide_round_discounts
	 *
	 * @param float  $price   Tier price.
	 * @param float  $regular Regular price.
	 * @param string $label   Expected discount label.
	 */
	public function test_percent_label_ignores_float_noise( $price, $regular, $label ) {
		$tier  = new Tier( 1, 1, 1, Tier::MAX_UNITS, true, $price );
		$tiers = $this->make_service( $tier )->get_tiers( 1, 0, $regular, $regular );

		$this->assertSame( $label, $tiers[0]->get_formatted_percent() );
	}

	/**
	 * @return array<string, array{float, float, string}>
	 */
	public static function provide_round_discounts() {
		return [
			'90% of 79'  => [ 79 * 0.9, 79.0, '10%' ],
			'11 of 20'   => [ 11.0, 20.0, '45%' ],
			'8.64 of 12' => [ 8.64, 12.0, '28%' ],
		];
	}

	/**
	 * A discount that is not a whole number rounds down, so the label never overstates it:
	 * 50 of 65 is 23.08% off.
	 */
	public function test_percent_label_rounds_a_partial_discount_down() {
		$tier  = new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 50 );
		$tiers = $this->make_service( $tier )->get_tiers( 1, 0, 65.0, 65.0 );

		$this->assertSame( '23%', $tiers[0]->get_formatted_percent() );
	}

	/**
	 * With no listener the cart takes the tier's fixed value.
	 */
	public function test_cart_takes_the_fixed_tier_price() {
		$tier = new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 15 );

		$this->assertSame( 15.0, $this->make_service( $tier )->get_tiered_price( 1, 3, 0, 55.0 ) );
	}

	/**
	 * A listener reprices the cart and the tier table alike, and gets the tier and the active price.
	 */
	public function test_cart_and_table_agree_under_a_listener() {
		$low     = new Tier( 1, 1, 1, 9, true, 15 );
		$high    = new Tier( 2, 1, 10, Tier::MAX_UNITS, true, 10 );
		$service = $this->make_service( $low, $high );
		$seen    = [];
		add_filter(
			'alondra_tier_price',
			function ( $price, $tier, $basis ) use ( &$seen ) {
				$seen[] = [ $tier, $basis ];
				return $price / 2;
			},
			10,
			3
		);

		$this->assertSame( 7.5, $service->get_tiered_price( 1, 5, 0, 55.0 ) );
		$this->assertSame( 5.0, $service->get_tiered_price( 1, 10, 0, 55.0 ) );
		$this->assertSame( [ $low, 55.0 ], $seen[0] );

		$tiers = $service->get_tiers( 1, 0, 55.0, 65.0 );
		$this->assertSame( [ 7.5, 5.0 ], array_column( $tiers, 'price' ) );
		$this->assertSame( [ $high, 55.0 ], end( $seen ) );
	}

	/**
	 * Null declines the tier: the cart keeps its active price and the table drops the row.
	 */
	public function test_null_declines_the_tier() {
		$low     = new Tier( 1, 1, 1, 9, true, 15 );
		$high    = new Tier( 2, 1, 10, Tier::MAX_UNITS, true, 10 );
		$service = $this->make_service( $low, $high );
		add_filter(
			'alondra_tier_price',
			function ( $price, $tier ) use ( $low ) {
				return $tier === $low ? null : $price;
			},
			10,
			2
		);

		$this->assertSame( 55.0, $service->get_tiered_price( 1, 5, 0, 55.0 ) );
		$this->assertSame( 10.0, $service->get_tiered_price( 1, 10, 0, 55.0 ) );

		$tiers = $service->get_tiers( 1, 0, 55.0 );
		$this->assertCount( 1, $tiers );
		$this->assertSame( 10, $tiers[0]->min_units );
	}

	/**
	 * Filter output free cannot use as a price.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function invalid_prices() {
		return [
			'numeric string' => [ '5' ],
			'negative'       => [ -1.0 ],
			'array'          => [ [ 5.0 ] ],
			'NAN'            => [ NAN ],
			'INF'            => [ INF ],
		];
	}

	/**
	 * Invalid output falls back to free's price in the cart and in the table.
	 *
	 * @dataProvider invalid_prices
	 *
	 * @param mixed $invalid Listener output.
	 */
	public function test_invalid_output_falls_back( $invalid ) {
		$service = $this->make_service( new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 15 ) );
		add_filter(
			'alondra_tier_price',
			function () use ( $invalid ) {
				return $invalid;
			}
		);

		$this->assertSame( 15.0, $service->get_tiered_price( 1, 3, 0, 55.0 ) );
		$this->assertSame( 15.0, $service->get_tiers( 1, 0, 55.0 )[0]->price );
	}

	/**
	 * A group with a fixed tier for 1-9 and a percentage tier (not fixed, value 10) from 10 up.
	 *
	 * @return TieredPricingService
	 */
	private function make_mixed_service() {
		return $this->make_service(
			new Tier( 1, 1, 1, 9, true, 15 ),
			new Tier( 2, 1, 10, Tier::MAX_UNITS, false, 10 )
		);
	}

	/**
	 * Free cannot price a percentage tier, so the cart keeps the active price in its range
	 * instead of charging the stored number per unit.
	 */
	public function test_cart_skips_a_tier_that_is_not_fixed() {
		$service = $this->make_mixed_service();

		$this->assertSame( 15.0, $service->get_tiered_price( 1, 5, 0, 55.0 ) );
		$this->assertSame( 55.0, $service->get_tiered_price( 1, 10, 0, 55.0 ) );
	}

	/**
	 * The tier table drops the percentage row.
	 */
	public function test_table_omits_a_tier_that_is_not_fixed() {
		$tiers = $this->make_mixed_service()->get_tiers( 1, 0, 55.0 );

		$this->assertCount( 1, $tiers );
		$this->assertSame( 15.0, $tiers[0]->price );
		$this->assertSame( 9, $tiers[0]->max_units );
	}

	/**
	 * The price range runs from the fixed tier to the regular price, never down to the stored number.
	 */
	public function test_price_range_ignores_a_tier_that_is_not_fixed() {
		update_option( PreferencesService::PREF_OPTION, [ PreferencesService::PREF_OVERWRITE_PRODUCT_PRICE => true ] );
		$service = $this->make_mixed_service();
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '55' );
		$product->set_price( '55' );

		$this->assertSame( wc_format_price_range( 15.0, 55.0 ), $service->get_price( '', $product, 0 ) );
	}

	/**
	 * A listener can still price a tier that is not fixed; it gets null as free's price.
	 */
	public function test_a_listener_prices_a_tier_that_is_not_fixed() {
		$service = $this->make_mixed_service();
		$seen    = [];
		add_filter(
			'alondra_tier_price',
			function ( $price, $tier, $basis ) use ( &$seen ) {
				if ( $tier->is_fixed ) {
					return $price;
				}
				$seen[] = $price;
				return $basis * ( 100 - $tier->value ) / 100;
			},
			10,
			3
		);

		$this->assertSame( 49.5, $service->get_tiered_price( 1, 10, 0, 55.0 ) );
		$this->assertSame( [ 15.0, 49.5 ], array_column( $service->get_tiers( 1, 0, 55.0 ), 'price' ) );
		$this->assertSame( [ null, null ], $seen );
	}

	/**
	 * Invalid output for a tier that is not fixed falls back to declining it, never to the stored number.
	 *
	 * @dataProvider invalid_prices
	 *
	 * @param mixed $invalid Listener output.
	 */
	public function test_invalid_output_declines_a_tier_that_is_not_fixed( $invalid ) {
		$service = $this->make_service( new Tier( 1, 1, 1, Tier::MAX_UNITS, false, 10 ) );
		add_filter(
			'alondra_tier_price',
			function () use ( $invalid ) {
				return $invalid;
			}
		);

		$this->assertSame( 55.0, $service->get_tiered_price( 1, 3, 0, 55.0 ) );
		$this->assertSame( [], $service->get_tiers( 1, 0, 55.0 ) );
	}

	/**
	 * Run $callback with a 10% tax, prices entered as $entered and shown as $shown.
	 *
	 * @param string   $entered `yes` when prices are entered with tax.
	 * @param string   $shown   `incl` or `excl`.
	 * @param callable $callback Receives a product priced 100 as entered.
	 * @return void
	 */
	private function with_tax_display( string $entered, string $shown, callable $callback ) {
		$names = [ 'woocommerce_calc_taxes', 'woocommerce_prices_include_tax', 'woocommerce_tax_display_shop' ];
		$old   = array_map( 'get_option', $names );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $entered );
		update_option( 'woocommerce_tax_display_shop', $shown );
		$rate_id = \WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			]
		);
		try {
			$product = new \WC_Product_Simple();
			$product->set_regular_price( '100' );
			$product->save();
			$callback( $product );
		} finally {
			\WC_Tax::_delete_tax_rate( $rate_id );
			foreach ( $names as $i => $name ) {
				false === $old[ $i ] ? delete_option( $name ) : update_option( $name, $old[ $i ] );
			}
		}
	}

	/**
	 * Prices entered without tax and shown with it: the table adds the tax to each tier and to the struck price.
	 */
	public function test_display_tiers_follow_the_shop_tax_display() {
		$service = $this->make_service( new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 80 ) );
		$this->with_tax_display(
			'no',
			'incl',
			function ( $product ) use ( $service ) {
				$tiers = $service->get_display_tiers( $product, 0 );
				$this->assertEqualsWithDelta( 88.0, $tiers[0]->price, 0.001 );
				$this->assertEqualsWithDelta( 110.0, $tiers[0]->regular_price, 0.001 );
			}
		);
	}

	/**
	 * Prices entered with tax and shown without it: the table takes the tax off.
	 */
	public function test_display_tiers_drop_the_tax_when_shown_without_it() {
		$service = $this->make_service( new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 88 ) );
		$this->with_tax_display(
			'yes',
			'excl',
			function ( $product ) use ( $service ) {
				$this->assertEqualsWithDelta( 80.0, $service->get_display_tiers( $product, 0 )[0]->price, 0.001 );
			}
		);
	}

	/**
	 * The display conversion never reaches the cart: the line price stays the stored tier price.
	 */
	public function test_cart_price_ignores_the_tax_display() {
		$service = $this->make_service( new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 80 ) );
		$this->with_tax_display(
			'no',
			'incl',
			function () use ( $service ) {
				$this->assertSame( 80.0, $service->get_tiered_price( 1, 3, 0, 100.0 ) );
			}
		);
	}

	/**
	 * The replaced main price shows the tier as the table does, never the stored number under a taxed table.
	 */
	public function test_replaced_price_follows_the_shop_tax_display() {
		update_option( PreferencesService::PREF_OPTION, [ PreferencesService::PREF_OVERWRITE_PRODUCT_PRICE => true ] );
		$service = $this->make_service( new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 80 ) );
		$this->with_tax_display(
			'no',
			'incl',
			function ( $product ) use ( $service ) {
				$this->assertSame( wc_price( 88.0 ), $service->get_price( '', $product, 0 ) );
			}
		);
	}

	/**
	 * The replaced variable range shows each tier in the shop's display, not the stored number.
	 */
	public function test_replaced_variable_price_follows_the_shop_tax_display() {
		update_option( PreferencesService::PREF_OPTION, [ PreferencesService::PREF_OVERWRITE_PRODUCT_PRICE => true ] );
		$service = $this->make_service( new Tier( 1, 1, 1, Tier::MAX_UNITS, true, 80 ) );
		$this->with_tax_display(
			'no',
			'incl',
			function () use ( $service ) {
				$parent = new \WC_Product_Variable();
				$parent->save();
				$variation = new \WC_Product_Variation();
				$variation->set_parent_id( $parent->get_id() );
				$variation->set_regular_price( '100' );
				$variation->save();
				\WC_Product_Variable::sync( $parent->get_id() );
				$variable = wc_get_product( $parent->get_id() );

				$this->assertInstanceOf( \WC_Product_Variable::class, $variable );
				$this->assertSame( wc_price( 88.0 ), $service->get_variable_price( '', $variable, 0 ) );
			}
		);
	}
}
