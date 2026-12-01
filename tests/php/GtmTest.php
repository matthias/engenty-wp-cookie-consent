<?php
/**
 * Tag Manager: a container's tags as services, the containers a page loads and who puts them there.
 *
 * @package Cookie_Dialog
 */

/**
 * Cookie_Dialog_Gtm.
 */
class GtmTest extends Cookie_Dialog_TestCase {

	/**
	 * A published container as gtm.js writes it: the data block, then the runtime.
	 *
	 * @param array  $tags    Tags.
	 * @param string $runtime Code after the data.
	 * @return string
	 */
	private function container( array $tags, $runtime = '' ) {
		$data = array(
			'resource' => array(
				'version' => '42',
				'macros'  => array(),
				'tags'    => $tags,
			),
		);
		return "\n// Copyright 2012 Google Inc. All rights reserved.\n(function(){\n\nvar data = " . wp_json_encode( $data, JSON_UNESCAPED_SLASHES ) . ";\n" . $runtime . "\n})()";
	}

	public function test_tags_become_services_with_their_cookies() {
		$js  = $this->container(
			array(
				array(
					'function'  => '__googtag',
					'vtp_tagId' => 'G-ABC123XYZ',
					'tag_id'    => 1,
				),
				array(
					'function'      => '__gaawe',
					'vtp_eventName' => 'file_download',
					'tag_id'        => 2,
				),
				array(
					'function'         => '__awct',
					'vtp_conversionId' => '808613606',
					'tag_id'           => 3,
				),
				array(
					'function' => '__html',
					'vtp_html' => "<script type=\"text/gtmscript\">!function(f,b,e,v,n,t,s){}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init', '123');</script>",
					'tag_id'   => 4,
				),
				array(
					'function' => '__html',
					'vtp_html' => '<script type="text/gtmscript">console.log("own");</script>',
					'tag_id'   => 5,
				),
				array(
					'function' => '__ua',
					'tag_id'   => 6,
				),
				array(
					'function' => '__paused',
					'tag_id'   => 7,
				),
			)
		);
		$out = Cookie_Dialog_Gtm::parse( $js );
		$by  = array_column( $out['services'], null, 'preset' );

		$this->assertSame( '', $out['error'] );
		$this->assertSame( 6, $out['tags'], 'A paused tag does not count.' );
		$this->assertSame( array( 'G-ABC123XYZ' ), $by['ga4']['ids'] );
		$this->assertSame( 2, $by['ga4']['tags'] );
		$this->assertContains( '_ga', $by['ga4']['cookies'] );
		$this->assertSame( array( 'AW-808613606' ), $by['google-ads']['ids'] );
		$this->assertArrayHasKey( 'meta-pixel', $by );
		$this->assertContains( '_fbp', $by['meta-pixel']['cookies'] );
		$this->assertSame( 1, $out['custom'], 'The tag nobody knows stays a custom tag.' );
		$this->assertSame( 'Universal Analytics', $out['other'][0]['name'] );
		$this->assertArrayNotHasKey( 'google-tag-manager', $by );
	}

	public function test_a_template_is_known_by_its_code() {
		$js  = $this->container(
			array(
				array(
					'function' => '__cvt_123_45',
					'vtp_id'   => '9876',
					'tag_id'   => 1,
				),
			),
			'var t=function(){return "https:\/\/static.hotjar.com\/c\/hotjar-"};'
		);
		$out = Cookie_Dialog_Gtm::parse( $js );

		$this->assertSame( array( 'hotjar' ), array_column( $out['services'], 'preset' ) );
		$this->assertSame( 0, $out['custom'] );
	}

	public function test_what_is_no_container() {
		$this->assertNotSame( '', Cookie_Dialog_Gtm::parse( '<html>Not Found</html>' )['error'] );
		$this->assertSame( 'GTM-W5FQX8Z', Cookie_Dialog_Gtm::id( ' gtm-w5fqx8z ' ) );
		$this->assertSame( '', Cookie_Dialog_Gtm::id( 'UA-12345-1' ) );
	}

	public function test_containers_on_the_pages_and_whether_they_wait() {
		$snippet = "(function(w,d,s,l,i){j.src='https://www.googletagmanager.com/gtm.js?id='+i;})(window,document,'script','dataLayer','%s');";
		$pages   = array(
			'https://example.test/'      => array(
				'body' => '<head><script>' . sprintf( $snippet, 'GTM-THEIRS1' ) . '</script>'
					. '<script type="text/plain" data-cookie-category="statistics marketing" data-cookie-dialog-held="gtm">' . sprintf( $snippet, 'GTM-OURS111' ) . '</script>'
					. '<script type="application/json" id="cookie-dialog-config">{"gtm":"GTM-CONFIG1"}</script>'
					. '<script type="text/plain" data-cookie-service="google-tag-manager">' . sprintf( $snippet, 'GTM-HELD111' ) . '</script></head>',
			),
			'https://example.test/about' => array(
				'body' => '<script>' . sprintf( $snippet, 'GTM-THEIRS1' ) . '</script>',
			),
		);
		$found   = Cookie_Dialog_Gtm::found( $pages );

		$this->assertSame( array( '/', '/about' ), $found['GTM-THEIRS1']['paths'] );
		$this->assertTrue( $found['GTM-THEIRS1']['theirs'] );
		$this->assertFalse( $found['GTM-THEIRS1']['held'] );
		$this->assertTrue( $found['GTM-OURS111']['ours'] );
		$this->assertFalse( $found['GTM-OURS111']['theirs'] );
		$this->assertTrue( $found['GTM-HELD111']['held'] );
		$this->assertArrayNotHasKey( 'GTM-CONFIG1', $found, "The dialog's configuration loads nothing." );
	}

	public function test_a_container_in_the_customizer_belongs_to_the_theme() {
		$option = 'theme_mods_' . get_stylesheet();
		$kept   = get_option( $option, null );
		update_option( $option, array( 'header_code' => "<script>gtm('GTM-CUSTOM9')</script>" ) );
		$source = Cookie_Dialog_Gtm::source( 'GTM-CUSTOM9' );
		null === $kept ? delete_option( $option ) : update_option( $option, $kept );

		$this->assertSame( 'theme', $source['kind'] );
		$this->assertSame( 'unknown', Cookie_Dialog_Gtm::source( 'GTM-NOWHERE' )['kind'] );
	}

	public function test_taking_over_loads_it_with_consent_mode_and_adds_its_services() {
		set_transient(
			Cookie_Dialog_Gtm::CACHE . 'GTM-TAKE123',
			array(
				'id'       => 'GTM-TAKE123',
				'at'       => time(),
				'error'    => '',
				'services' => array(
					array(
						'preset'   => 'ga4',
						'name'     => 'Google Analytics 4',
						'category' => 'statistics',
						'ids'      => array( 'G-ABC123XYZ' ),
						'tags'     => 1,
						'cookies'  => array( '_ga' ),
					),
				),
				'other'    => array(),
				'custom'   => 0,
				'tags'     => 1,
			),
			HOUR_IN_SECONDS
		);
		$result = Cookie_Dialog_Checks::fix( 'gtm_take', array( 'id' => 'GTM-TAKE123' ) );
		delete_transient( Cookie_Dialog_Gtm::CACHE . 'GTM-TAKE123' );
		$config = Cookie_Dialog_Config::get();

		$this->assertIsArray( $result );
		$this->assertSame( 'GTM-TAKE123', $config['google']['gtm'] );
		$this->assertTrue( $config['google']['consentMode'] );
		$this->assertContains( 'ga4', array_column( $config['services'], 'id' ) );
	}
}
