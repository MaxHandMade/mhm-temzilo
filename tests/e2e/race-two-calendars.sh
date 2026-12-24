#!/usr/bin/env bash
# İki takvimde yarış: üç ayrı alıcı AYNI saati AYNI ANDA Store API ile gönderir; siteye iki takvimi olan bir eklenti kuruludur.
# Beklenen: iki 200 ve bir 409 mhmtemzilo_slot_taken; iki etkin rezervasyon, ayrı takvimlerde, ayrı alıcı adreslerinden.
#
# Eklenti (tests/fixtures/two-calendars) docker/mu-plugins altına kopyalanır ve betik nasıl biterse bitsin (hata, Ctrl+C) kaldırılır.
# Üç koşul sağlanmadan sonuç sayılmaz: eklenti HTTP isteğinde etkin (iki takvimin saatleri farklı), alıcıların adresleri
# gerçekten ayrı (docker/mu-plugins/temzilo-dev-ip.php; yoksa IP kilidi onları sıraya dizer), istekler istemciden bakınca
# aynı anda yolda (hepsi, ilk yanıt dönmeden gönderilmiş). Sunucuda aynı anda işlendikleri ayrıca kanıtlanmaz.
#
# Gerçek HTTP: yerel Docker yığını (docker/docker-compose.yml, http://localhost:8110). Betik kendi ürününü kurar; sonunda ürünü,
# siparişlerini ve rezervasyonlarını siler, çalışma saatleri ile havale ayarını geri yükler.
#
# Kullanım (depo kökünden): bash tests/e2e/race-two-calendars.sh   — pakete girmez (tests/).
set -euo pipefail

BASE="${MHMTEMZILO_E2E_URL:-http://localhost:8110}"
DC=(docker compose -f docker/docker-compose.yml exec -T wpcli)
ADDON=tests/fixtures/two-calendars/two-calendars.php
TARGET=docker/mu-plugins/two-calendars.php
IPS=(203.0.113.31 203.0.113.32 203.0.113.33)

# Yalnız docker çağrısında yol çevirisi kapalı (Git Bash); curl yerel yolları (/tmp, /dev/null) çevrilmiş ister.
wp() { MSYS_NO_PATHCONV=1 "${DC[@]}" wp "$@" 2>/dev/null; }

[ -f "$ADDON" ] || { echo "$ADDON yok; depo kökünden çalıştırın." >&2; exit 1; }
[ ! -e "$TARGET" ] || { echo "$TARGET zaten var ve bu koşu kurmadı; önce kendiniz kaldırın." >&2; exit 1; }

TMP="$(mktemp -d)"
INSTALLED=0
CHANGED=0

# shellcheck disable=SC2016 # Tek tırnak bilerek: PHP kodu; veri STDIN'den gelir.
cleanup() {
	local rc=$?
	trap - EXIT
	trap '' INT TERM HUP
	wait # Yolda kalan istek temizlikten sonra sipariş yazmasın.
	if [ "$INSTALLED" = 1 ]; then rm -f "$TARGET" || rc=1; fi
	if [ "$CHANGED" = 1 ]; then
		local state
		state=$(wp eval '
$s    = json_decode( stream_get_contents( STDIN ), true );
$mine = array_map( "intval", get_posts( array( "post_type" => "product", "post_status" => "any", "numberposts" => -1, "fields" => "ids", "meta_key" => "_two_calendars_run", "meta_value" => $s["run"] ) ) );
global $wpdb;
$res = MhmTemzilo\Db\Schema::table( "reservations" );
foreach ( $mine as $pid ) {
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$res} WHERE product_id = %d", $pid ) ) as $id ) {
		foreach ( array( "occupancy", "events" ) as $t ) { $wpdb->delete( MhmTemzilo\Db\Schema::table( $t ), array( "reservation_id" => (int) $id ) ); }
	}
	$wpdb->delete( $res, array( "product_id" => $pid ) );
}
foreach ( wc_get_orders( array( "limit" => -1, "status" => array_keys( wc_get_order_statuses() ) ) ) as $order ) {
	foreach ( $order->get_items() as $item ) { if ( in_array( (int) $item->get_product_id(), $mine, true ) ) { $order->delete( true ); break; } }
}
foreach ( $mine as $pid ) { wp_delete_post( $pid, true ); }
foreach ( $s["options"] as $name => $value ) { null === $value ? delete_option( $name ) : update_option( $name, $value ); }
do_action( "mhmtemzilo_flush_availability" );
foreach ( $s["options"] as $name => $value ) { if ( get_option( $name, null ) !== $value ) { exit( 1 ); } }
echo "temiz";
' < "$TMP/state.json" || true)
		if [ "$state" != temiz ]; then
			echo "KALDI: temizlik tamamlanmadı; önceki ayarlar: $(cat "$TMP/state.json")" >&2
			rc=1
		fi
	fi
	rm -rf "$TMP"
	exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

INSTALLED=1
cp "$ADDON" "$TARGET"

# Önceki ayarlar ve bu koşunun imzası; temizlik yalnız imzalı ürüne ve onun kayıtlarına dokunur.
# shellcheck disable=SC2016
wp eval '
$options = array();
foreach ( array( "mhmappt_schedule", "woocommerce_bacs_settings" ) as $name ) { $options[ $name ] = get_option( $name, null ); }
echo wp_json_encode( array( "run" => wp_generate_uuid4(), "options" => $options ) );
' > "$TMP/state.json"
grep -q '"options"' "$TMP/state.json" || { echo "Önceki ayarlar okunamadı." >&2; exit 1; }

# Kurulum: 1. takvim (mağazanın saatleri) her gün 09:00–21:00; ön süre 0; randevulu sabit ürün; havale açık.
CHANGED=1
# shellcheck disable=SC2016
PID=$(wp eval '
$s = json_decode( stream_get_contents( STDIN ), true );
update_option( "woocommerce_bacs_settings", array_merge( (array) $s["options"]["woocommerce_bacs_settings"], array( "enabled" => "yes" ) ) );
$d = array( array( "from" => "09:00", "to" => "21:00" ) );
MhmTemzilo\Schedule\WeeklySchedule::save( array( $d, $d, $d, $d, $d, $d, $d ) );
$p = new WC_Product_Simple();
$p->set_name( "Temzilo e2e iki takvim" );
$p->set_regular_price( "100" );
$p->set_virtual( true );
$p->set_status( "publish" );
foreach ( array( "_two_calendars_run" => $s["run"], "_mhmappt_enabled" => "yes", "_mhmappt_duration" => "30", "_mhmappt_pricing" => "fixed", "_mhmappt_lead_hours" => "0", "_mhmappt_horizon_days" => "14" ) as $k => $v ) { $p->update_meta_data( $k, $v ); }
echo $p->save();
' < "$TMP/state.json")

# Takvimin o günkü boş saatleri, satır satır (seçici isteği; seçilen takvim eklentinin parametresiyle gider).
offered() { # <takvim> <gün>
	curl -s "$BASE/wp-json/mhmtemzilo/v1/availability?product=$PID&day=$2&two_calendars_choice=$1" \
		| php -r '$d = json_decode( stream_get_contents( STDIN ), true ); if ( ! isset( $d["slots"] ) ) { exit( 1 ); } foreach ( $d["slots"] as $s ) { echo $s["start"], "\n"; }' | tr -d '\r' | sort
}

# İki takvimin de boş olduğu ilk saat (kapalı güne ya da dolu saate denk gelebilir: gün gün bakılır).
SLOT=""
for n in 2 3 4 5 6 7 8; do
	DAY=$(date -d "+$n days" +%F)
	offered 1 "$DAY" > "$TMP/slots1" || { echo "Saat listesi alınamadı ($DAY)" >&2; exit 1; }
	offered 2 "$DAY" > "$TMP/slots2" || { echo "Saat listesi alınamadı ($DAY)" >&2; exit 1; }
	if [ -s "$TMP/slots1" ] && cmp -s "$TMP/slots1" "$TMP/slots2"; then
		echo "KALDI: eklenti etkin değil; iki takvim aynı saatleri sunuyor ($DAY)." >&2
		exit 1
	fi
	SLOT=$(comm -12 "$TMP/slots1" "$TMP/slots2" | head -n 1)
	[ -z "$SLOT" ] || break
done
[ -n "$SLOT" ] || { echo "İki takvimde birden boş saat bulunamadı." >&2; exit 1; }
echo "Ürün $PID, saat $SLOT; 1. takvimde $(wc -l < "$TMP/slots1"), 2. takvimde $(wc -l < "$TMP/slots2") boş saat"

# Alıcı hazırla: sepete ekle, son Nonce'u sakla.
prepare() {
	local n="$1" jar="$TMP/jar$1" nonce nonce2
	nonce=$(curl -s -D - -o /dev/null -c "$jar" -b "$jar" "$BASE/wp-json/wc/store/v1/cart" | tr -d '\r' | awk -F': ' 'tolower($1)=="nonce"{print $2}')
	nonce2=$(curl -s -D - -o /dev/null -c "$jar" -b "$jar" -H "Nonce: $nonce" -H 'Content-Type: application/json' \
		-d "{\"id\":$PID,\"quantity\":1}" "$BASE/wp-json/wc/store/v1/cart/add-item" | tr -d '\r' | awk -F': ' 'tolower($1)=="nonce"{print $2}')
	echo "${nonce2:-$nonce}" > "$TMP/nonce$n"
}

# fire <alıcı> <IP>. Gövde ASCII: Windows curl komut satırındaki UTF-8 argümanı kod sayfasıyla bozar (rest_invalid_json).
fire() {
	local n="$1" ip="$2" body
	body=$(printf '{"billing_address":{"first_name":"Yaris","last_name":"Testi","email":"takvim%s@example.test","phone":"05550000000","address_1":"x","city":"Istanbul","postcode":"34000","country":"TR","state":"TR34"},"payment_method":"bacs","extensions":{"mhmtemzilo":{"slots":["%s"]},"two-calendars":{"calendar":0}}}' "$n" "$SLOT")
	echo "${EPOCHREALTIME//[!0-9]/}" > "$TMP/from$n"
	curl -s -o "$TMP/out$n" -w '%{http_code}' -c "$TMP/jar$n" -b "$TMP/jar$n" -H "Nonce: $(cat "$TMP/nonce$n")" -H "X-Temzilo-Test-IP: $ip" \
		-H 'Content-Type: application/json' -d "$body" "$BASE/wp-json/wc/store/v1/checkout" > "$TMP/code$n"
	echo "${EPOCHREALTIME//[!0-9]/}" > "$TMP/to$n"
}

for n in 1 2 3; do prepare "$n"; done
for n in 1 2 3; do fire "$n" "${IPS[n - 1]}" & done
wait

for n in 1 2 3; do echo "Alıcı $n: $(cat "$TMP/code$n") $(head -c 160 "$TMP/out$n")"; done
# Etkin satırlar: "takvim başlangıç adres"; adres alıcıların hiçbirininki değilse "?".
# shellcheck disable=SC2016
printf '%s\n' "$PID" "${IPS[@]}" | wp eval '
$ips = explode( "\n", trim( stream_get_contents( STDIN ) ) );
$pid = (int) array_shift( $ips );
$ips = array_combine( array_map( "md5", $ips ), $ips );
global $wpdb;
foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM " . MhmTemzilo\Db\Schema::table( "reservations" ) . " WHERE product_id = %d AND status IN (\"held\", \"confirmed\") ORDER BY resource_id", $pid ) ) as $r ) {
	echo $r->resource_id, " ", str_replace( " ", "T", $r->starts_at ), "Z ", $ips[ $r->ip_hash ] ?? "?", "\n";
}
' > "$TMP/rows" || { echo "Rezervasyonlar okunamadı." >&2; exit 1; }
sed 's/^/Etkin: takvim /' "$TMP/rows"

if [ "$(awk '{print $3}' "$TMP/rows" | grep -v '?' | sort -u | wc -l)" != "$(wc -l < "$TMP/rows")" ]; then
	echo "KALDI: rezervasyonların adresleri alıcıların ayrı adresleri değil; docker/mu-plugins/temzilo-dev-ip.php işlemiyor (bağlı mı, ortam local mi, başlık adı doğru mu)." >&2
	exit 1
fi
if [ "$(sort -n "$TMP"/from? | tail -n 1)" -ge "$(sort -n "$TMP"/to? | head -n 1)" ]; then
	echo "KALDI: istekler zamanda çakışmadı; yarış kurulmadı." >&2
	exit 1
fi

codes=$(printf '%s\n' "$(cat "$TMP/code1")" "$(cat "$TMP/code2")" "$(cat "$TMP/code3")" | sort | tr '\n' ' ')
if [ "$codes" = "200 200 409 " ] && grep -q '"code":"mhmtemzilo_slot_taken"' "$TMP"/out? \
	&& [ "$(awk '{print $1, $2}' "$TMP/rows")" = "$(printf '1 %s\n2 %s' "$SLOT" "$SLOT")" ]; then
	echo "GEÇTİ: iki başarılı talep ayrı takvimlerde, üçüncüsü 409 mhmtemzilo_slot_taken."
	exit 0
fi
echo "KALDI: kodlar [$codes], etkin $(wc -l < "$TMP/rows")" >&2
exit 1
