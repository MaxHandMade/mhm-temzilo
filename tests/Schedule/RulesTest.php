<?php
/**
 * Kurallar testleri.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Schedule;

use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- alan adları sözleşmeyle camelCase (spec §5).

class RulesTest extends TemziloTestCase {

	public function test_rules_defaults(): void {
		$r = Rules::load();
		$this->assertSame( 30, $r->durationDefault );
		$this->assertSame( 24, $r->leadHours );
		$this->assertSame( 14, $r->horizonDays );
		$this->assertSame( 0, $r->bufferMin );
		$this->assertSame( 24, $r->bankHoldHours );
		$this->assertSame( 45, $r->cardHoldMin );
		$this->assertTrue( $r->reminderOn );
		$this->assertSame( 24, $r->reminderHours );
		$this->assertSame( '', $r->policyText );
		$this->assertSame( 24, $r->retentionMonths );
		$this->assertFalse( $r->deleteDataOnUninstall );
	}

	public function test_rules_reject_non_multiple_of_15(): void {
		$res = Rules::save( array( 'durationDefault' => 20 ) );
		$this->assertWPError( $res );
		$this->assertSame( 'mhmtemzilo_invalid_step', $res->get_error_code() );
		$this->assertSame( 30, Rules::load()->durationDefault );
	}

	public function test_rules_horizon_capped_62(): void {
		$this->assertWPError( Rules::save( array( 'horizonDays' => 63 ) ) );
		$this->assertWPError( Rules::save( array( 'horizonDays' => 0 ) ) );
		$ok = Rules::save( array( 'horizonDays' => 62 ) );
		$this->assertInstanceOf( Rules::class, $ok );
		$this->assertSame( 62, Rules::load()->horizonDays );
	}

	public function test_rules_card_hold_minimum_15(): void {
		$this->assertWPError( Rules::save( array( 'cardHoldMin' => 10 ) ) );
		$this->assertInstanceOf( Rules::class, Rules::save( array( 'cardHoldMin' => 15 ) ) );
	}

	public function test_rules_save_merges_and_keeps_uninstall_flag_in_same_option(): void {
		Rules::save(
			array(
				'deleteDataOnUninstall' => true,
				'policyText'            => 'Kural metni',
			)
		);
		$raw = get_option( 'mhmappt_rules' );
		$this->assertTrue( $raw['deleteDataOnUninstall'] );
		$this->assertSame( 'Kural metni', Rules::load()->policyText );
		$this->assertSame( 30, Rules::load()->durationDefault );
	}

	public function test_saves_fire_schedule_changed(): void {
		$n = 0;
		add_action(
			'mhmtemzilo_schedule_changed',
			static function () use ( &$n ) {
				++$n;
			}
		);
		Rules::save( array( 'durationDefault' => 45 ) );
		$this->assertSame( 1, $n );
		Rules::save( array( 'durationDefault' => 20 ) );
		$this->assertSame( 1, $n, 'başarısız kayıt olay tetiklememeli' );
	}

	public function test_duration_default_above_max_rejected(): void {
		$res = Rules::save( array( 'durationDefault' => 495 ) );
		$this->assertWPError( $res );
		$this->assertSame( 30, Rules::load()->durationDefault );
		$this->assertNotWPError( Rules::save( array( 'durationDefault' => Rules::DURATION_MAX ) ) );
	}

	public function test_stored_over_max_does_not_block_other_saves(): void {
		update_option( Rules::OPTION, array( 'durationDefault' => 600 ), false );
		$this->assertNotWPError( Rules::save( array( 'bufferMin' => 15 ) ) );
		$this->assertSame( 600, Rules::load()->durationDefault );
	}

	public function test_resending_stored_over_max_duration_does_not_block_save(): void {
		update_option( Rules::OPTION, array( 'durationDefault' => 600 ), false );
		$this->assertNotWPError(
			Rules::save(
				array(
					'durationDefault' => 600,
					'bufferMin'       => 15,
				)
			)
		);
		$this->assertSame( 600, Rules::load()->durationDefault );
		$this->assertSame( 15, Rules::load()->bufferMin );
	}

	public function test_changed_duration_above_max_gets_invalid_value_code(): void {
		update_option( Rules::OPTION, array( 'durationDefault' => 600 ), false );
		$res = Rules::save( array( 'durationDefault' => 495 ) );
		$this->assertWPError( $res );
		$this->assertSame( 'mhmtemzilo_invalid_value', $res->get_error_code() );
		$this->assertSame( 600, Rules::load()->durationDefault );
	}

	/**
	 * (R54) Adım hatası iletisi tek çevrilebilir cümledir: alan adı ayrı bir `__()` ile cümleye yapıştırılmaz
	 * (çeviri dillerinde cümle bozulur). Her ileti kendi msgid'iyle çevirmene gider.
	 */
	public function test_step_error_is_one_translatable_sentence_per_field(): void {
		$seen   = array();
		$filter = static function ( $translation, $text ) use ( &$seen ) {
			$seen[] = $text;
			return $translation;
		};
		add_filter( 'gettext', $filter, 10, 2 );
		try {
			$dur = Rules::save( array( 'durationDefault' => 50 ) );
			$buf = Rules::save( array( 'bufferMin' => 10 ) );
		} finally {
			remove_filter( 'gettext', $filter, 10 );
		}
		$this->assertInstanceOf( \WP_Error::class, $dur );
		$this->assertInstanceOf( \WP_Error::class, $buf );
		$this->assertContains( 'The appointment length must be a multiple of %d minutes.', $seen );
		$this->assertContains( 'The buffer must be a multiple of %d minutes.', $seen );
		$this->assertSame( 'The appointment length must be a multiple of 15 minutes.', $dur->get_error_message() );
		$this->assertNotContains( '%1$s must be a multiple of %2$d minutes.', $seen, 'bileşik ileti kalmadı' );
	}

	public function test_calendar_feed_is_off_by_default_and_survives_a_partial_save(): void {
		$this->assertFalse( Rules::load()->calendarFeedOn );
		$this->assertFalse( Rules::load()->calendarFeedNames );
		Rules::save(
			array(
				'calendarFeedOn'    => true,
				'calendarFeedNames' => true,
			)
		);
		// Çalışma saatleri ekranı aynı seçeneği takvim alanları olmadan kaydeder.
		Rules::save( array( 'bufferMin' => 15 ) );
		$this->assertTrue( Rules::load()->calendarFeedOn );
		$this->assertTrue( Rules::load()->calendarFeedNames );
	}

	public function test_on_change_gets_old_and_new_on_the_first_save_too(): void {
		delete_option( Rules::OPTION );
		$seen = array();
		Rules::onChange(
			static function ( Rules $old, Rules $rules ) use ( &$seen ): void {
				$seen[] = array( $old->reminderHours, $rules->reminderHours );
			}
		);
		Rules::save( array( 'reminderHours' => 48 ) );
		Rules::save( array( 'reminderHours' => 12 ) );
		Rules::save( array( 'reminderHours' => 12 ) );
		$this->assertSame( array( array( 24, 48 ), array( 48, 12 ) ), $seen );
	}

	public function test_from_stored_fills_missing_fields_and_survives_a_broken_value(): void {
		$this->assertSame( 48, Rules::fromStored( array( 'reminderHours' => 48 ) )->reminderHours );
		$this->assertSame( 14, Rules::fromStored( array( 'reminderHours' => 48 ) )->horizonDays );
		$this->assertSame( 24, Rules::fromStored( 'bozuk' )->reminderHours );
		$this->assertSame( 24, Rules::fromStored( false )->reminderHours );
	}
}
