<?php
/**
 * =====================================================================
 *  KAFE MASA REZERVASYON SISTEMI - YONETICI GIRISI
 * ---------------------------------------------------------------------
 *  Bu sayfa Auth::kontrol() CAGIRMAZ: cagirirsa giris yapmamis kullanici
 *  kendini surekli bu sayfaya yonlendiren bir donguye girer.
 *
 *  Akis:
 *    GET  -> formu goster
 *    POST -> CSRF + girisYap(); basariliysa 303 ile panele git
 * =====================================================================
 */

require_once __DIR__ . '/../app/bootstrap.php';

$authDosyasi = APP_DIZIN . '/Auth.php';
if (!is_file($authDosyasi)) {
    http_response_code(500);
    die('app/Auth.php bulunamadı. kafe-rezervasyon klasörünün tamamını XAMPP htdocs altına kopyalayın (sadece login.php yetmez).');
}
require_once $authDosyasi;

/**
 * Ders hesabi (admin/admin123) satirini dosyadan uretir.
 * Auth.php eski kopyadaysa (dersHesabiniSagla yok) SQL burada calisir;
 * boylece "sadece login.php guncelledim" senaryosu da hash yazar.
 */
function login_ders_admin_hazirla(): void
{
    if (method_exists(Auth::class, 'dersHesabiniSagla')) {
        Auth::dersHesabiniSagla();

        return;
    }

    $hash = password_hash('admin123', PASSWORD_DEFAULT);
    if (!is_string($hash) || $hash === '') {
        throw new RuntimeException('password_hash üretilemedi. PHP bcrypt kapalı olabilir.');
    }

    $mevcut = Database::fetchOne(
        'SELECT id, sifre
           FROM yoneticiler
          WHERE LOWER(TRIM(kullanici_adi)) = LOWER(:adi)
          LIMIT 1',
        [':adi' => 'admin']
    );

    if ($mevcut === null) {
        Database::execute(
            'INSERT INTO yoneticiler (kullanici_adi, sifre, ad_soyad)
             VALUES (:adi, :hash, :ad)',
            [
                ':adi'  => 'admin',
                ':hash' => $hash,
                ':ad'   => 'Sistem Yöneticisi',
            ]
        );

        return;
    }

    $eski = trim((string) $mevcut['sifre']);
    if (str_starts_with($eski, '$2a$') || str_starts_with($eski, '$2b$')) {
        $eski = '$2y$' . substr($eski, 4);
    }

    if ($eski === '' || !password_verify('admin123', $eski)) {
        Database::execute(
            'UPDATE yoneticiler SET sifre = :hash WHERE id = :id',
            [
                ':hash' => $hash,
                ':id'   => (int) $mevcut['id'],
            ]
        );
    }
}

function login_veritabani_mesaji(Throwable $e): string
{
    $kod = 0;
    if ($e instanceof PDOException) {
        $kod = (int) ($e->errorInfo[1] ?? 0);
        if ($kod === 0 && preg_match('/\[(\d{4})\]/', $e->getMessage(), $m)) {
            $kod = (int) $m[1];
        }
    }

    $mesaj = match ($kod) {
        1045 => 'MySQL kullanıcı adı veya şifresi reddedildi. Bu, kafe şifresi değil: app/config.php içindeki DB_USER / DB_PASS değerlerini XAMPP MySQL ile eşleştirin (varsayılan root ve boş şifre).',
        1049 => 'kafe_rezervasyon veritabanı yok. phpMyAdmin\'den kafe-rezervasyon/database.sql dosyasını içe aktarın.',
        1146 => 'yoneticiler tablosu yok. phpMyAdmin\'den database.sql dosyasını kafe_rezervasyon veritabanına içe aktarın.',
        2002, 2003 => 'MySQL sunucusuna ulaşılamıyor. XAMPP Control Panel\'de MySQL\'i Start ile açın.',
        default => 'Veritabanı hatası. XAMPP\'ta MySQL çalışıyor mu? database.sql içe aktarıldı mı? app/config.php içinde DB_NAME=kafe_rezervasyon doğru mu?',
    };

    if (defined('APP_DEBUG') && APP_DEBUG) {
        $mesaj .= ' Ayrıntı: ' . $e->getMessage();
    }

    return $mesaj;
}

// Zaten icerdeyse formu tekrar gostermek yaniltir; panele al.
if (Auth::girisYapildiMi()) {
    yonlendir('index.php', 303);
}

if (post_istegi_mi()) {
    // 419 die yerine flash: "sifre hatali" ile karismasin.
    if (!csrf_dogrula()) {
        flash_ekle('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin (çerez / CSRF).', 'warning');
        yonlendir('login.php', 303);
    }

    // Asil adlar: kullanici_adi / sifre. Yedek: tarayici autofill bazen
    // username / password gonderir; bos anahtar o zaman "sifre hatali"
    // gibi gorunurdu.
    $kullaniciAdi = post('kullanici_adi');
    if ($kullaniciAdi === '') {
        $kullaniciAdi = post('username');
    }
    $sifre = post('sifre');
    if ($sifre === '') {
        $sifre = post('password');
    }

    if (method_exists(Database::class, 'hatayiFirlat')) {
        Database::hatayiFirlat(true);
    }

    $dersHesabi = strcasecmp($kullaniciAdi, 'admin') === 0
        && hash_equals('admin123', $sifre);

    try {
        Database::baglanti();

        if ($dersHesabi) {
            login_ders_admin_hazirla();
        }

        if (Auth::girisYap($kullaniciAdi, $sifre)) {
            flash_ekle('Hoş geldiniz. Oturumunuz açıldı.', 'success');
            yonlendir('index.php', 303);
        }
    } catch (PDOException $e) {
        error_log('[login] PDO: ' . $e->getMessage());
        flash_ekle(login_veritabani_mesaji($e), 'danger');
        yonlendir('login.php', 303);
    } catch (RuntimeException $e) {
        error_log('[login] ' . $e->getMessage());
        flash_ekle(login_veritabani_mesaji($e), 'danger');
        yonlendir('login.php', 303);
    }

    // Ayni mesaj: kullanici adi mi sifre mi yanlis, soylemiyoruz.
    flash_ekle('Kullanıcı adı veya şifre hatalı.', 'danger');
    yonlendir('login.php', 303);
}

$sayfaBasligi    = 'Yönetici girişi';
$sayfaAciklamasi = 'Yönetim paneli girişi';
$aktifSayfa      = 'giris';
require __DIR__ . '/../partials/admin-header.php';
?>

<div class="admin-giris-sahne">
    <div class="admin-giris-pano">
        <p class="kafe-rozet mb-3"><?= e(SITE_ADI) ?> · <?= e(KAFE_ACILIS) ?>–<?= e(KAFE_KAPANIS) ?></p>
        <h1 class="h2 mb-3">Kasa ofisi</h1>
        <p class="kafe-alinti kafe-alinti-karanlik mb-3">
            Günlük defter, salon planı, yalnızca yetkili oturum.
        </p>
        <p class="mb-0">Masa düzeni ve rezervasyon durumu buradan yönetilir. Müşteri formu bu oturumu kullanmaz.</p>
    </div>
    <div class="kafe-kart admin-giris-kart">
        <div class="kafe-bolum-baslik mb-4">
            <p class="kafe-ust-etiket">Personel</p>
            <h2 class="h4">Yönetici girişi</h2>
            <p>Panel yalnızca yetkili hesaplarla açılır.</p>
        </div>

        <form method="post" action="login.php" class="kafe-form" novalidate>
            <?= csrf_field() ?>

            <div class="mb-3">
                <label class="form-label" for="kullanici_adi">Kullanıcı adı</label>
                <input class="form-control" type="text" id="kullanici_adi"
                       name="kullanici_adi" autocomplete="username"
                       required autofocus>
            </div>

            <div class="mb-4">
                <label class="form-label" for="sifre">Şifre</label>
                <input class="form-control" type="password" id="sifre"
                       name="sifre" autocomplete="current-password" required>
            </div>

            <button type="submit" class="btn btn-kafe w-100">Giriş yap</button>
        </form>
    </div>
</div>

<?php
require __DIR__ . '/../partials/admin-footer.php';
