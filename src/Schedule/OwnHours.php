<?php
/**
 * Hizmetin kendi haftalık çalışma saatleri: ebeveyn ürünün `_mhmappt_hours` metası. Boş = genel saatler; değilse yedi günün
 * (0 = Pazartesi) JSON listesi, `mhmappt_schedule` ile aynı biçimde.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Schedule;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar sözleşmeyle camelCase.

/**
 * Metayı okur ve yargılar. Saat hesabında tek okuyucusu `Availability\HoursSource`'tur; genel saatlerle ve istisnalarla
 * nasıl birleştiği orada durur.
 */
final class OwnHours {

	/**
	 * Ürün meta anahtarı.
	 */
	public const META = '_mhmappt_hours';

	/**
	 * Çöpte olmayan ürün durumları (`Menu::bookableProducts()` ile aynı).
	 */
	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Kayıtlı değer → hafta. Meta içe aktarma ya da REST ile de gelebilir: yedi günü tam olmayan ya da kurallara uymayan değer
	 * genel saatler sayılır. Eksik günleri "kapalı" saymak satışı sessizce durdururdu.
	 *
	 * @param mixed $stored Ham meta.
	 * @return array<int,list<array{from:string,to:string}>>|null Null = genel saatler. Yedi boş gün geçerlidir: hiç açık değil.
	 */
	public static function parse( mixed $stored ): ?array {
		$week = self::decode( $stored );
		$week = null === $week ? null : WeeklySchedule::validate( $week );
		return is_wp_error( $week ) ? null : $week;
	}

	/**
	 * Ürünün kendi saatleri. Ürünün satışta olup olmadığına BAKMAZ: satıştan kaldırılan hizmetin verilmiş randevuları kendi
	 * saatlerinde taşınır. Silinmiş ürünün metası da yoktur → genel saatler.
	 *
	 * @param int $productId Ebeveyn ürün (varyasyonun kendi değeri okunmaz; 0 = bilinmiyor).
	 * @return array<int,list<array{from:string,to:string}>>|null Null = genel saatler.
	 */
	public static function of( int $productId ): ?array {
		return $productId > 0 ? self::parse( get_metadata( 'post', $productId, self::META, true ) ) : null;
	}

	/**
	 * Kayıtlı bir değer var ama okunamıyor mu: `of()` bunu da genel saatler sayar, ürün ekranı ise ayırt eder.
	 *
	 * @param int $productId Ebeveyn ürün.
	 */
	public static function isUnreadable( int $productId ): bool {
		$raw = $productId > 0 ? get_metadata( 'post', $productId, self::META, true ) : '';
		return ! empty( $raw ) && null === self::parse( $raw );
	}

	/**
	 * Ürün ekranının gizli alanı → hafta. `parse()`'tan farkı: bozuk değer sessizce genel saatlere dönmez, hata olur; hiç açık
	 * günü olmayan hafta da kaydedilmez.
	 *
	 * @param mixed $raw Alanın değeri (ters bölüleri kaldırılmış).
	 * @return array<int,list<array{from:string,to:string}>>|\WP_Error|null Null = genel saatler.
	 */
	public static function fromField( mixed $raw ): array|\WP_Error|null {
		if ( is_string( $raw ) && '' === trim( $raw ) ) {
			return null;
		}
		$week = self::decode( $raw );
		if ( null === $week ) {
			return new \WP_Error( 'mhmtemzilo_invalid_hours', __( 'The hours could not be read.', 'mhm-temzilo' ) );
		}
		$week = WeeklySchedule::validate( $week );
		if ( ! is_wp_error( $week ) && ! array_filter( $week ) ) {
			return new \WP_Error( 'mhmtemzilo_no_open_day', __( 'At least one day must be open.', 'mhm-temzilo' ) );
		}
		return $week;
	}

	/**
	 * Ürünün kendi saatleri var ve en az bir günü açık mı (hiç açılmayan hafta alınamaz).
	 *
	 * @param int $productId Ebeveyn ürün.
	 */
	public static function hasOpenDay( int $productId ): bool {
		return (bool) array_filter( self::of( $productId ) ?? array() );
	}

	/**
	 * Haftayı meta değerine çevirir.
	 *
	 * @param array<int,list<array{from:string,to:string}>> $week Doğrulanmış hafta.
	 */
	public static function encode( array $week ): string {
		return (string) wp_json_encode( array_values( $week ) );
	}

	/**
	 * Kendi saatleri olan hizmetler, ada göre: randevulu ve çöpte olmayan ürünler.
	 *
	 * @param string[] $statuses Yazı durumları (vars. taslaklar da).
	 * @return list<array{id:int,name:string,days:list<list<array{from:string,to:string}>>,edit_url:string}>
	 */
	public static function services( array $statuses = self::STATUSES ): array {
		$posts = get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => $statuses,
				'posts_per_page'         => -1, // Yalnız kendi saatleri olanlar; kesilen liste birini "genel saatlerde" gösterirdi.
				'orderby'                => array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				),
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- yönetici ekranı.
					array(
						'key'   => '_mhmappt_enabled',
						'value' => 'yes',
					),
					array(
						'key'     => self::META,
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$week = self::of( $post->ID );
			if ( null === $week ) {
				continue;
			}
			$edit  = (string) get_edit_post_link( $post->ID, 'raw' );
			$out[] = array(
				'id'       => $post->ID,
				'name'     => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'days'     => array_values( $week ),
				'edit_url' => '' === $edit ? '' : $edit . '#mhmtemzilo_product_data',
			);
		}
		return $out;
	}

	/**
	 * JSON metni → tam yedi günlük liste; değilse null.
	 *
	 * @param mixed $raw Ham değer.
	 * @return list<mixed>|null
	 */
	private static function decode( mixed $raw ): ?array {
		$days = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $days ) && array_is_list( $days ) && 7 === count( $days ) ? $days : null;
	}
}
