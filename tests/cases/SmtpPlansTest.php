<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * The plan cards carry the production values, not the mock ones.
 *
 * The three plans shown in the plugin are the first three Cloud SMTP products
 * sold by Link Nacional: the name, the volume, the price and the checkout
 * link come from production. Both surfaces share the same data.
 */
class SmtpPlansTest extends WpTestCase {

	/**
	 * The three production plans, in the order shown on the cards.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function production_plans(): array {
		return array(
			array(
				'name'   => 'Starter SMTP 50k',
				'volume' => '50k',
				'price'  => 'R$74,95',
				'url'    => 'https://cliente.linknacional.com.br/cart.php?a=add&pid=51920&billingcycle=monthly&skipconfig=1',
			),
			array(
				'name'   => 'Starter II SMTP 100K',
				'volume' => '100k',
				'price'  => 'R$149,95',
				'url'    => 'https://cliente.linknacional.com.br/cart.php?a=add&pid=110095&billingcycle=monthly&skipconfig=1',
			),
			array(
				'name'   => 'Growth SMTP 200K',
				'volume' => '200k',
				'price'  => 'R$299,95',
				'url'    => 'https://cliente.linknacional.com.br/cart.php?a=add&pid=120093&billingcycle=monthly&skipconfig=1',
			),
		);
	}

	public function test_the_plan_cards_use_the_production_names_volumes_and_prices(): void {
		$plans = WcForceAuthSettings::smtp_plans();

		$this->assertSame( 3, count( $plans ), 'three plans are shown' );

		foreach ( $this->production_plans() as $i => $expected ) {
			$plan = $plans[ $i ] ?? array();

			$this->assertSame( $expected['name'], $plan['name'] ?? '', 'plan ' . $i . ' carries the production name' );
			$this->assertSame( $expected['volume'], $plan['volume'] ?? '', 'plan ' . $i . ' carries the production volume' );
			$this->assertSame( $expected['price'], $plan['price'] ?? '', 'plan ' . $i . ' carries the production price' );
			$this->assertSame( $expected['url'], $plan['url'] ?? '', 'plan ' . $i . ' links to the production checkout' );
		}
	}

	public function test_the_card_badge_shows_the_production_plan_name(): void {
		foreach ( WcForceAuthSettings::smtp_plans() as $i => $plan ) {
			$expected = $this->production_plans()[ $i ]['name'];
			$badge    = '' !== (string) ( $plan['badge'] ?? '' ) ? $plan['badge'] : $plan['name'];

			$this->assertSame( $expected, $badge, 'the badge shows the production plan name' );
		}
	}

	public function test_the_block_receives_the_same_production_plans(): void {
		$payload = WcForceAuthBlockSmtp::payload();

		$this->assertArrayHasKey( 'plans', $payload, 'the block payload carries the plans' );
		$this->assertSame(
			WcForceAuthSettings::smtp_plans(),
			$payload['plans'],
			'both surfaces read the same plan data'
		);
	}

	/**
	 * The five features chosen for the cards: short, decision-helping and the
	 * same on every plan (the plans differ by sending volume, shown separately).
	 *
	 * @return string[]
	 */
	private function card_features(): array {
		return array(
			'Live guided setup',
			'Premium shared IP',
			'Reports dashboard',
			'SPF, DKIM and DMARC authentication',
			'No commitment',
		);
	}

	public function test_each_card_shows_at_most_five_curated_features(): void {
		foreach ( WcForceAuthSettings::smtp_plans() as $i => $plan ) {
			$feats = array_values( (array) ( $plan['feats'] ?? array() ) );

			$this->assertSame( $this->card_features(), $feats, 'plan ' . $i . ' carries the five curated features' );
			$this->assertTrue( count( $feats ) <= 5, 'plan ' . $i . ' never lists more than five features' );
		}
	}

	public function test_no_mock_plan_value_survives(): void {
		$files = array(
			WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthSettings.php',
			WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthBlockSmtp.php',
			WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js',
		);

		$mock = array(
			'R$ 49,90',
			'R$ 89,90',
			'R$ 129,90',
			"'Essential'",
			"'Most chosen'",
			"'Scale'",
			'cloud-smtp/essencial',
			'cloud-smtp/100k',
			'cloud-smtp/150k',
		);

		foreach ( $files as $file ) {
			$source = (string) file_get_contents( $file );

			foreach ( $mock as $value ) {
				$this->assertNotContains( $value, $source, basename( $file ) . ' does not carry the mock value ' . $value );
			}
		}
	}
}
