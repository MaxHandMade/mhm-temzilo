<?php
/**
 * Bir akışın veritabanı izi: adlı kilitler, işlem sınırları ve rezervasyon, doluluk, olay tablolarına giden her ifade, sırayla.
 *
 * İz koşudan koşuya değişmez: tablo öneki, kimlikler, özetler ve kayıt anında üretilen zamanlar yer tutucu olur
 * (`<reservation1>`, `<time2>`). Aynı değer akış boyunca aynı yer tutucudur; randevu saatleri okunur kalır.
 *
 * Akış başlamadan var olan satırlar numarasını `start()` anında, randevu sırasıyla alır. Yalnız ifadelerdeki ilk görünüşe
 * bakılsaydı iki satırı ters sırada kilitleyen kod da aynı izi verirdi: ters gelen satır yine "1" olurdu.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Support;

final class StatementLog {

	/**
	 * Kayıttan sonra eklenmesine izin verilen okumalar: akış → [ düzenli ifade, en çok kaç kez ]. İfade normalleştirilmiş satıra
	 * uygulanır. Yalnız düz SELECT eşleşir; kilit, yazma ve `FOR UPDATE` hiçbir zaman. Her girdi, nedenini söyleyen bir yorum taşır.
	 *
	 * @var array<string,list<array{0:string,1:int}>>
	 */
	public const ALLOWED_READS = array(
		// Saat değiştirme: satırın takvimi ve siparişi kilitlerden önce; siparişin etkin satırlarının takvimleri kilitlerden önce
		// (hangileri kilitlenecek) ve kilitlerin altında (hepsi kilitli mi).
		'admin_move'                 => array( array( self::READS_CALENDAR, 1 ), array( self::READS_ORDER_CALENDARS, 2 ) ),
		'customer_move'              => array( array( self::READS_CALENDAR, 1 ), array( self::READS_ORDER_CALENDARS, 2 ) ),
		// Mola ayarlıyken tek satır bırakma: hangi takvimin kilitleneceği, bırakılan satır başına bir kez.
		'admin_cancels_one_break_15' => array( array( self::READS_CALENDAR, 1 ) ),
		'hold_expires'               => array( array( self::READS_CALENDAR, 2 ) ),
		'late_payment_time_taken'    => array( array( self::READS_CALENDAR, 2 ) ),
	);

	/** Tek satırın takvimi, birincil anahtarla. */
	private const READS_CALENDAR = '/^SELECT resource_id, order_id FROM `\{prefix\}mhmappt_reservations` WHERE id = <reservation\d+>$/';

	/** Siparişin etkin satırlarının takvimleri. */
	private const READS_ORDER_CALENDARS = "/^SELECT DISTINCT resource_id FROM `\{prefix\}mhmappt_reservations` WHERE order_id = <order\d+> AND FIND_IN_SET\(status, 'held,confirmed'\) ORDER BY resource_id$/";

	/**
	 * Metni değişebilen kayıtlı okumalar: akış → [ kayıttaki satır, yeni satır ], ikisi de tam metin. Yeni satır kayıttakinin
	 * yerinde durmalıdır ve her girdi bir kez kullanılır. Yalnız düz SELECT; her girdi, nedenini söyleyen bir yorum taşır.
	 *
	 * @var array<string,list<array{0:string,1:string}>>
	 */
	public const ALLOWED_CHANGES = array(
		// Yönetici yanıtındaki dolu koltuk sayısı takvim başına gruplanır (`ReservationRepository::seatsBooked()`).
		'admin_add'                  => array(
			array(
				"SELECT product_id, starts_at, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-14 08:00:00' AND '2031-07-14 08:00:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-14 08:00:00') GROUP BY product_id, starts_at",
				"SELECT product_id, starts_at, resource_id, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-14 08:00:00' AND '2031-07-14 08:00:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-14 08:00:00') GROUP BY product_id, starts_at, resource_id",
			),
		),
		'admin_move'                 => array(
			array(
				"SELECT product_id, starts_at, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-15 07:00:00' AND '2031-07-15 07:00:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-15 07:00:00') GROUP BY product_id, starts_at",
				"SELECT product_id, starts_at, resource_id, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-15 07:00:00' AND '2031-07-15 07:00:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-15 07:00:00') GROUP BY product_id, starts_at, resource_id",
			),
		),
		'admin_cancels_one_break_0'  => array(
			array(
				"SELECT product_id, starts_at, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-14 08:30:00' AND '2031-07-14 08:30:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-14 08:30:00') GROUP BY product_id, starts_at",
				"SELECT product_id, starts_at, resource_id, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-14 08:30:00' AND '2031-07-14 08:30:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-14 08:30:00') GROUP BY product_id, starts_at, resource_id",
			),
		),
		'admin_cancels_one_break_15' => array(
			array(
				"SELECT product_id, starts_at, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-14 08:30:00' AND '2031-07-14 08:30:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-14 08:30:00') GROUP BY product_id, starts_at",
				"SELECT product_id, starts_at, resource_id, COUNT(*) AS n, MIN(capacity) AS cap FROM `{prefix}mhmappt_reservations` WHERE FIND_IN_SET(status, 'held,confirmed,completed,no_show') AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= '<time1>' ) AND starts_at BETWEEN '2031-07-14 08:30:00' AND '2031-07-14 08:30:00' AND FIND_IN_SET(product_id, '<product1>') AND FIND_IN_SET(starts_at, '2031-07-14 08:30:00') GROUP BY product_id, starts_at, resource_id",
			),
		),
	);

	/** Kimlik sütunu → yer tutucu adı. `id` satırın tablosuna göre adlandırılır. */
	private const ID_COLUMNS = array(
		'reservation_id' => 'reservation',
		'product_id'     => 'product',
		'variation_id'   => 'variation',
		'order_id'       => 'order',
		'order_item_id'  => 'item',
	);

	/** Tablo → `id` sütununun yer tutucu adı. */
	private const TABLES = array(
		'reservations' => 'reservation',
		'occupancy'    => 'unit',
		'events'       => 'event',
	);

	/**
	 * Ham ifadeler.
	 *
	 * @var list<string>
	 */
	private array $raw = array();

	/**
	 * Yer tutucular: ad → değer → sıra.
	 *
	 * @var array<string,array<string,int>>
	 */
	private array $names = array();

	/**
	 * Kurucu.
	 *
	 * @param string $prefix            Tablo öneki.
	 * @param string $appointments_from Y-m-d: bu günden önceki zamanlar randevu değil, kayıt anında üretilmiştir.
	 */
	public function __construct( private string $prefix, private string $appointments_from ) {}

	/** Dinlemeye başlar. */
	public function start(): void {
		global $wpdb;
		$rows        = $wpdb->get_results( "SELECT id AS reservation_id, product_id, variation_id, order_id, order_item_id FROM {$this->prefix}mhmappt_reservations ORDER BY starts_at, id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test; tablo adı önek + sabit ad.
		$this->raw   = array();
		$this->names = array();
		foreach ( $rows as $row ) {
			$this->know( $row );
		}
		add_filter( 'query', array( $this, 'listen' ), PHP_INT_MAX );
	}

	/**
	 * Dinlemeyi bitirir.
	 *
	 * @return list<string> Normalleştirilmiş iz.
	 */
	public function stop(): array {
		remove_filter( 'query', array( $this, 'listen' ), PHP_INT_MAX );
		return $this->lines();
	}

	/**
	 * Satırın kimliklerine, ifadelerde görünmeden önce numara verir.
	 *
	 * @param array<string,string|int|null> $row Kimlik sütunu → değer.
	 */
	public function know( array $row ): void {
		foreach ( $row as $column => $id ) {
			$this->id( self::ID_COLUMNS[ $column ], (string) $id );
		}
	}

	/**
	 * `query` süzgeci: ifadeyi not eder, değiştirmez.
	 *
	 * @param string $query İfade.
	 */
	public function listen( $query ): string {
		$this->raw[] = (string) $query;
		return (string) $query;
	}

	/**
	 * Toplanan ifadelerin izi.
	 *
	 * @return list<string>
	 */
	public function lines(): array {
		$out = array();
		foreach ( $this->raw as $query ) {
			$query = trim( (string) preg_replace( '/\s+/', ' ', $GLOBALS['wpdb']->remove_placeholder_escape( $query ) ) );
			if ( preg_match_all( "/\\b(GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS)\\s*\\((?:\\s*'([^']*)')?/i", $query, $locks, PREG_SET_ORDER ) ) {
				foreach ( $locks as $lock ) { // Bekleme süresi yazılmaz.
					$out[] = trim( strtoupper( $lock[1] ) . ' ' . $this->values( $lock[2] ?? '' ) );
				}
			} elseif ( preg_match( '/^(START TRANSACTION|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE SAVEPOINT)\b/i', $query ) ) {
				$out[] = $query;
			} elseif ( $this->touches_tables( $query ) ) {
				$out[] = $this->statement( $query );
			}
		}
		return $out;
	}

	/**
	 * Kayıtla karşılaştırır: kayıttaki her satır, sırasıyla, yeni izde de vardır. Fazla satır yalnız izinli okuma, değişmiş satır
	 * yalnız izinli değişiklik olabilir.
	 *
	 * @param string                                            $flow     Akış.
	 * @param string[]                                          $expected Kayıt.
	 * @param string[]                                          $actual   Yeni iz.
	 * @param array<string,list<array{0:string,1:int}>>|null    $reads    İzinli okumalar (null = `ALLOWED_READS`).
	 * @param array<string,list<array{0:string,1:string}>>|null $changes  İzinli değişiklikler (null = `ALLOWED_CHANGES`).
	 * @return string Boş = aynı; değilse ilk farkın yeri ve çevresi.
	 */
	public static function compare( string $flow, array $expected, array $actual, ?array $reads = null, ?array $changes = null ): string {
		$reads   = ( $reads ?? self::ALLOWED_READS )[ $flow ] ?? array();
		$changes = ( $changes ?? self::ALLOWED_CHANGES )[ $flow ] ?? array();
		$at      = 0;
		$now     = 0;
		$total   = count( $actual );
		while ( $now < $total ) {
			$line = $actual[ $now ];
			if ( isset( $expected[ $at ] ) && ( $expected[ $at ] === $line || self::use_change( $expected[ $at ], $line, $changes ) ) ) {
				++$at;
			} elseif ( ! self::use_read( $line, $reads ) ) {
				break;
			}
			++$now;
		}
		if ( count( $expected ) === $at && $total === $now ) {
			return '';
		}
		$show = static fn( array $lines ): string => implode( "\n", array_map( static fn( string $l ): string => '    ' . $l, $lines ) );
		return sprintf(
			"satır %d (kayıtta %d, yeni izde %d satır)\n  öncesi:\n%s\n  kayıt:\n%s\n  yeni:\n%s",
			$at + 1,
			count( $expected ),
			$total,
			$show( array_slice( $expected, max( 0, $at - 2 ), min( 2, $at ) ) ),
			$show( array_slice( $expected, $at, 3 ) ),
			$show( array_slice( $actual, $now, 3 ) )
		);
	}

	/**
	 * Satır izinli bir okumaysa hakkından bir düşer.
	 *
	 * @param string                      $line  Yeni satır.
	 * @param list<array{0:string,1:int}> $reads Akışın izinli okumaları; kalan haklar.
	 */
	private static function use_read( string $line, array &$reads ): bool {
		if ( ! self::is_plain_read( $line ) ) {
			return false;
		}
		foreach ( $reads as $i => [ $pattern, $left ] ) {
			if ( $left > 0 && preg_match( $pattern, $line ) ) {
				$reads[ $i ][1] = $left - 1;
				return true;
			}
		}
		return false;
	}

	/**
	 * Kayıttaki satırın yeni metni izinliyse girdiyi kullanır.
	 *
	 * @param string                         $recorded Kayıttaki satır.
	 * @param string                         $line     Yeni satır.
	 * @param list<array{0:string,1:string}> $changes  Akışın izinli değişiklikleri; kullanılmamış olanlar.
	 */
	private static function use_change( string $recorded, string $line, array &$changes ): bool {
		$i = array_search( array( $recorded, $line ), $changes, true );
		if ( false === $i || ! self::is_plain_read( $recorded ) || ! self::is_plain_read( $line ) ) {
			return false;
		}
		unset( $changes[ $i ] );
		return true;
	}

	/**
	 * Düz SELECT mi (kilitsiz).
	 *
	 * @param string $line Normalleştirilmiş satır.
	 */
	private static function is_plain_read( string $line ): bool {
		return preg_match( '/^SELECT\b/i', $line ) && ! preg_match( '/\b(FOR UPDATE|FOR SHARE|LOCK IN SHARE MODE)\b/i', $line );
	}

	/**
	 * İfade üç tablodan birine dokunuyor mu. `SHOW` sayılmaz: wpdb sütun bilgisini süreç başına bir kez okur, iz o testten önce
	 * neyin koştuğuna bağlı olurdu.
	 *
	 * @param string $query İfade.
	 */
	private function touches_tables( string $query ): bool {
		return ! preg_match( '/^SHOW\b/i', $query ) && preg_match( '/\b' . preg_quote( $this->prefix, '/' ) . 'mhmappt_(' . implode( '|', array_keys( self::TABLES ) ) . ')\b/', $query );
	}

	/**
	 * Tek ifadenin izi.
	 *
	 * @param string $query İfade.
	 * @throws \RuntimeException `INSERT` ayrıştırılamadı.
	 */
	private function statement( string $query ): string {
		// `INSERT … (sütunlar) VALUES (değerler)`: değerin ne olduğunu sütunu söyler.
		if ( preg_match( '/^(INSERT INTO `?\w+`? \()([^)]*)(\) VALUES \()(.*)(\))$/i', $query, $m ) ) {
			$columns = array_map( static fn( string $c ): string => trim( $c, '` ' ), explode( ',', $m[2] ) );
			preg_match_all( "/'(?:[^'\\\\]|\\\\.)*'|[^,\\s]+/", $m[4], $values );
			if ( count( $columns ) !== count( $values[0] ) ) {
				throw new \RuntimeException( esc_html( "Sütun ve değer sayısı farklı: {$query}" ) );
			}
			foreach ( $columns as $i => $column ) {
				$values[0][ $i ] = $this->column_value( $column, $values[0][ $i ] );
			}
			return $this->values( $m[1] . $m[2] . $m[3] . implode( ', ', $values[0] ) . $m[5] );
		}
		preg_match( '/mhmappt_(' . implode( '|', array_keys( self::TABLES ) ) . ')\b/', $query, $table );
		$ids     = self::ID_COLUMNS + array( 'id' => self::TABLES[ $table[1] ] );
		$columns = implode( '|', array_keys( $ids ) );
		$number  = fn( array $m ): string => preg_replace_callback( '/\d+/', fn( array $n ): string => $this->id( $ids[ $m[2] ], $n[0] ), $m[3] );
		$query   = preg_replace_callback( "/(\\b($columns)`? ?(?:=|<>|!=|<=|>=|<|>) ?)('?\\d+'?)/", static fn( array $m ): string => $m[1] . $number( $m ), $query );
		$query   = preg_replace_callback( "/(\\b($columns)`? (?:NOT )?IN ?)(\\([\\d', ]+\\))/", static fn( array $m ): string => $m[1] . $number( $m ), $query );
		$query   = preg_replace_callback( "/(\\bFIND_IN_SET\\((?:\\w+\\.)?($columns), ?)('[\\d,]+')/", static fn( array $m ): string => $m[1] . $number( $m ), $query );
		return $this->values( $query );
	}

	/**
	 * `INSERT` değerinin izi.
	 *
	 * @param string $column Sütun.
	 * @param string $value  SQL değeri.
	 */
	private function column_value( string $column, string $value ): string {
		$kind = 'actor' === $column ? 'user' : ( self::ID_COLUMNS[ $column ] ?? null );
		return null === $kind ? $value : (string) preg_replace_callback( "/^('?)(\\d+)('?)$/", fn( array $m ): string => $m[1] . $this->id( $kind, $m[2] ) . $m[3], $value );
	}

	/**
	 * Sütundan bağımsız değerler: önek, kilit adındaki sipariş, özetler, üretilen zamanlar.
	 *
	 * @param string $text Metin.
	 */
	private function values( string $text ): string {
		$text = str_replace( array( $this->prefix . 'mhmappt_', $this->prefix . 'mhmtemzilo_' ), array( '{prefix}mhmappt_', '{prefix}mhmtemzilo_' ), $text );
		$text = preg_replace_callback( '/(mhmtemzilo_(?:order|mail)_)(\d+)/', fn( array $m ): string => $m[1] . $this->id( 'order', $m[2] ), $text );
		$text = preg_replace_callback( '/(?<![0-9a-f])[0-9a-f]{32}(?![0-9a-f])/', fn( array $m ): string => $this->name( 'hash', $m[0] ), $text );
		return (string) preg_replace_callback(
			'/\b\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}\b/',
			fn( array $m ): string => $m[0] >= $this->appointments_from ? $m[0] : $this->name( 'time', str_replace( 'T', ' ', $m[0] ) ),
			$text
		);
	}

	/**
	 * Kimliğin yer tutucusu; 0 ve boş "yok" demektir, olduğu gibi kalır.
	 *
	 * @param string $kind Ad.
	 * @param string $id   Kimlik.
	 */
	private function id( string $kind, string $id ): string {
		return 0 === (int) $id ? $id : $this->name( $kind, $id );
	}

	/**
	 * Değerin yer tutucusu, ilk görünüş sırasıyla.
	 *
	 * @param string $kind  Ad.
	 * @param string $value Değer.
	 */
	private function name( string $kind, string $value ): string {
		$this->names[ $kind ][ $value ] = $this->names[ $kind ][ $value ] ?? count( $this->names[ $kind ] ?? array() ) + 1;
		return '<' . $kind . $this->names[ $kind ][ $value ] . '>';
	}
}
