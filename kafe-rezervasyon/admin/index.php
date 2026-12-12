<?php
/**
 * =====================================================================
 *  KAFE MASA REZERVASYON SISTEMI - YONETIM PANELI (DASHBOARD)
 * ---------------------------------------------------------------------
 *  Bugunun ozeti: rezervasyon sayilari (view) + doluluk (masalar /
 *  rezervasyonlar). Sayilar TEK SEFERDE cekilir; masa listesini
 *  PHP'de donup her masa icin ayri SELECT atmak (N+1) 20 masalik
 *  bir kafede 21 gidis-donus demektir ve panel her acilista yavaslar.
 *
 *  v_gunluk_ozet view'i GROUP BY tarih yaptigi icin bugun hic kayit
 *  yoksa SATIR DONMEZ. Bunu "hata" sanmamak lazim: bos gun sifir
 *  demektir, fetchOne null gelir, asagida varsayilanlarla doldurulur.
 * =====================================================================
 */

require_once __DIR__ . '/../app/bootstrap.php';
require_once APP_DIZIN . '/Auth.php';

Auth::kontrol();

$bugun = date('Y-m-d');
$simdi = date('H:i:s');

/**
 * 1146 = tablo/view yok. MySQL VIEW eksigini de "Table" diye yazar.
 * Sema varsa CREATE VIEW dener; olmazsa sifir ozet + flash, sayfa cokmez.
 */
$adminOzetSql = 'SELECT tarih, toplam_rezervasyon, onayli_sayisi, iptal_sayisi,
            tamamlanan_sayisi, onayli_misafir
       FROM v_gunluk_ozet
      WHERE tarih = :tarih';

$ozetSatir = null;
try {
    $ozetSatir = Database::fetchOne($adminOzetSql, [':tarih' => $bugun]);
} catch (PDOException $e) {
    $kod = (int) ($e->errorInfo[1] ?? 0);
    if ($kod !== 1146) {
        throw $e;
    }

    $iyilesti = false;
    if (class_exists('Sema')) {
        try {
            Sema::gunlukOzetViewKur();
            $ozetSatir = Database::fetchOne($adminOzetSql, [':tarih' => $bugun]);
            $iyilesti = true;
        } catch (PDOException $e2) {
            error_log('[admin/index] v_gunluk_ozet: ' . $e2->getMessage());
        }
    }

    if (!$iyilesti) {
        try {
            $ozetSatir = Database::fetchOne(
                'SELECT tarih, toplam_rezervasyon, onayli_sayisi, iptal_sayisi,
                        tamamlanan_sayisi, onayli_misafir
                   FROM gunluk_ozet
                  WHERE tarih = :tarih',
                [':tarih' => $bugun]
            );
            $iyilesti = true;
        } catch (PDOException $e3) {
            $kod3 = (int) ($e3->errorInfo[1] ?? 0);
            if ($kod3 !== 1146) {
                throw $e3;
            }
        }
    }

    if (!$iyilesti) {
        flash_ekle(
            'Günlük özet görünümü eksik (VIEW `v_gunluk_ozet`; MySQL 1146 bunu tablo gibi yazar, hata metninde `gunluk_ozet` de görünebilir). '
            . 'XAMPP htdocs altına `app/schema.php` ve `app/bootstrap.php` dosyalarını kopyalayıp paneli yenileyin — uygulama VIEW’i kurar, tüm SQL’i yeniden import etmeniz gerekmez. '
            . 'Olmazsa phpMyAdmin’de database.sql bölüm 7’deki CREATE OR REPLACE VIEW `v_gunluk_ozet` ifadesini çalıştırın. '
            . '`rezervasyonlar` tablosu yoksa tam database.sql gerekir.',
            'danger'
        );
    }
}

$ozet = [
    'toplam_rezervasyon' => (int) ($ozetSatir['toplam_rezervasyon'] ?? 0),
    'onayli_sayisi'      => (int) ($ozetSatir['onayli_sayisi'] ?? 0),
    'iptal_sayisi'       => (int) ($ozetSatir['iptal_sayisi'] ?? 0),
    'tamamlanan_sayisi'  => (int) ($ozetSatir['tamamlanan_sayisi'] ?? 0),
    'onayli_misafir'     => (int) ($ozetSatir['onayli_misafir'] ?? 0),
];

$kapasiteYedek = [
    'toplam_masa'     => 0,
    'aktif_masa'      => 0,
    'pasif_masa'      => 0,
    'aktif_kapasite'  => 0,
    'bugun_dolu_masa' => 0,
    'simdi_dolu_masa' => 0,
];

try {
    // Isimli parametreler gercek prepared statement'ta bir kez kullanilabilir
    // (db.php, ATTR_EMULATE_PREPARES = false). Ayni tarihi iki yerde
    // :tarih yazmak HY093 hatasi verir; bu yuzden :t1 / :t2 ayrildi.
    $kapasite = Database::fetchOne(
        "SELECT
            (SELECT COUNT(*) FROM masalar) AS toplam_masa,
            (SELECT COUNT(*) FROM masalar WHERE durum = 'aktif') AS aktif_masa,
            (SELECT COUNT(*) FROM masalar WHERE durum = 'pasif') AS pasif_masa,
            (SELECT COALESCE(SUM(kapasite), 0) FROM masalar WHERE durum = 'aktif') AS aktif_kapasite,
            (SELECT COUNT(DISTINCT masa_id)
               FROM rezervasyonlar
              WHERE tarih = :t1 AND durum = 'onaylandi') AS bugun_dolu_masa,
            (SELECT COUNT(DISTINCT masa_id)
               FROM rezervasyonlar
              WHERE tarih = :t2
                AND durum = 'onaylandi'
                AND baslangic_saati <= :saat
                AND bitis_saati > :saat_bit) AS simdi_dolu_masa",
        [
            ':t1'        => $bugun,
            ':t2'        => $bugun,
            ':saat'      => $simdi,
            ':saat_bit'  => $simdi,
        ]
    ) ?? $kapasiteYedek;
} catch (PDOException $e) {
    if ((int) ($e->errorInfo[1] ?? 0) !== 1146) {
        throw $e;
    }
    $kapasite = $kapasiteYedek;
}

$aktifMasa     = (int) $kapasite['aktif_masa'];
$bugunDoluMasa = (int) $kapasite['bugun_dolu_masa'];
$simdiDoluMasa = (int) $kapasite['simdi_dolu_masa'];
$aktifKapasite = (int) $kapasite['aktif_kapasite'];

$gunlukDoluluk = $aktifMasa > 0
    ? (int) round(100 * $bugunDoluMasa / $aktifMasa)
    : 0;
$anlikDoluluk = $aktifMasa > 0
    ? (int) round(100 * $simdiDoluMasa / $aktifMasa)
    : 0;
$misafirDoluluk = $aktifKapasite > 0
    ? (int) round(100 * $ozet['onayli_misafir'] / $aktifKapasite)
    : 0;

$bugununKayitlari = [];
$kalanBugun       = 0;
$aksamDoluMasa    = 0;
$yediGunOnay      = 0;
$yaklasanlar      = [];
$aksamBas         = '19:00:00';
$aksamBit         = '21:00:00';
$haftaSon         = date('Y-m-d', strtotime('+6 days'));

try {
    $bugununKayitlari = Database::fetchAll(
        'SELECT r.rezervasyon_kodu, r.musteri_adi, r.baslangic_saati,
                r.bitis_saati, r.kisi_sayisi, r.durum, m.masa_adi
           FROM rezervasyonlar r
           INNER JOIN masalar m ON m.id = r.masa_id
          WHERE r.tarih = :tarih
          ORDER BY r.baslangic_saati, m.masa_adi',
        [':tarih' => $bugun]
    );

    $kalanBugun = (int) Database::fetchValue(
        "SELECT COUNT(*)
           FROM rezervasyonlar
          WHERE tarih = :t3
            AND durum = 'onaylandi'
            AND bitis_saati > :saat2",
        [':t3' => $bugun, ':saat2' => $simdi]
    );

    // Akşam penceresi varsayılan rezervasyon süresiyle aynı (19:00–21:00).
    // Yüzde DEĞİL: çakışma formülünün kendisi — o aralıkta kaç masa dolu.
    $aksamDoluMasa = (int) Database::fetchValue(
        "SELECT COUNT(DISTINCT masa_id)
           FROM rezervasyonlar
          WHERE tarih = :t6
            AND durum = 'onaylandi'
            AND baslangic_saati < :aksam_bit
            AND bitis_saati     > :aksam_bas",
        [
            ':t6'        => $bugun,
            ':aksam_bit' => $aksamBit,
            ':aksam_bas' => $aksamBas,
        ]
    );

    $yediGunOnay = (int) Database::fetchValue(
        "SELECT COUNT(*)
           FROM rezervasyonlar
          WHERE durum = 'onaylandi'
            AND tarih BETWEEN :g1 AND :g2",
        [':g1' => $bugun, ':g2' => $haftaSon]
    );

    $yaklasanlar = Database::fetchAll(
        "SELECT r.rezervasyon_kodu, r.musteri_adi, r.tarih, r.baslangic_saati,
                r.bitis_saati, r.kisi_sayisi, m.masa_adi
           FROM rezervasyonlar r
           INNER JOIN masalar m ON m.id = r.masa_id
          WHERE r.durum = 'onaylandi'
            AND (
                  (r.tarih = :t4 AND r.bitis_saati > :saat3)
                  OR r.tarih > :t5
                )
          ORDER BY r.tarih, r.baslangic_saati, m.masa_adi
          LIMIT 8",
        [
            ':t4'    => $bugun,
            ':saat3' => $simdi,
            ':t5'    => $bugun,
        ]
    );
} catch (PDOException $e) {
    if ((int) ($e->errorInfo[1] ?? 0) !== 1146) {
        throw $e;
    }
}

$simdiBosMasa = max(0, $aktifMasa - $simdiDoluMasa);

$sayfaBasligi    = 'Yönetim paneli';
$sayfaAciklamasi = 'Günlük rezervasyon özeti';
$aktifSayfa      = 'dashboard';
require __DIR__ . '/../partials/admin-header.php';
?>

<div class="admin-sayfa">
    <div class="kafe-bolum-baslik d-flex flex-wrap justify-content-between align-items-end gap-2">
        <div>
            <p class="kafe-ust-etiket mb-1">Kasa ofisi</p>
            <h1 class="h3 mb-1">Günlük özet</h1>
            <p><?= e(tarih_goster($bugun)) ?> &middot; saat <?= e(saat_goster($simdi)) ?></p>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg">
            <div class="admin-ozet-kart">
                <p class="admin-ozet-etiket">Toplam kayıt</p>
                <p class="admin-ozet-sayi"><?= e($ozet['toplam_rezervasyon']) ?></p>
            </div>
        </div>
        <div class="col-6 col-lg">
            <div class="admin-ozet-kart admin-ozet-onay">
                <p class="admin-ozet-etiket">Onaylı</p>
                <p class="admin-ozet-sayi"><?= e($ozet['onayli_sayisi']) ?></p>
            </div>
        </div>
        <div class="col-6 col-lg">
            <div class="admin-ozet-kart admin-ozet-kalan">
                <p class="admin-ozet-etiket">Kalan bugün</p>
                <p class="admin-ozet-sayi"><?= e($kalanBugun) ?></p>
            </div>
        </div>
        <div class="col-6 col-lg">
            <div class="admin-ozet-kart admin-ozet-iptal">
                <p class="admin-ozet-etiket">İptal</p>
                <p class="admin-ozet-sayi"><?= e($ozet['iptal_sayisi']) ?></p>
            </div>
        </div>
        <div class="col-6 col-lg">
            <div class="admin-ozet-kart admin-ozet-tamam">
                <p class="admin-ozet-etiket">Tamamlanan</p>
                <p class="admin-ozet-sayi"><?= e($ozet['tamamlanan_sayisi']) ?></p>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="kafe-kart h-100">
                <p class="admin-ozet-etiket mb-1">Bugünkü masa doluluğu</p>
                <p class="admin-ozet-sayi mb-1"><?= e($gunlukDoluluk) ?>%</p>
                <p class="small text-muted mb-0">
                    <?= e($bugunDoluMasa) ?> / <?= e($aktifMasa) ?> aktif masada
                    bugün onaylı rezervasyon var.
                </p>
                <div class="admin-bar mt-3" aria-hidden="true">
                    <span style="width: <?= e(min(100, $gunlukDoluluk)) ?>%"></span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="kafe-kart h-100">
                <p class="admin-ozet-etiket mb-1">Şu an dolu</p>
                <p class="admin-ozet-sayi mb-1"><?= e($anlikDoluluk) ?>%</p>
                <p class="small text-muted mb-0">
                    <?= e($simdiDoluMasa) ?> masa bu saatte onaylı rezervasyonda.
                </p>
                <div class="admin-bar mt-3" aria-hidden="true">
                    <span style="width: <?= e(min(100, $anlikDoluluk)) ?>%"></span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="kafe-kart h-100">
                <p class="admin-ozet-etiket mb-1">Onaylı misafir</p>
                <p class="admin-ozet-sayi mb-1"><?= e($ozet['onayli_misafir']) ?></p>
                <p class="small text-muted mb-0">
                    Aktif kapasite <?= e($aktifKapasite) ?> kişi
                    (<?= e($misafirDoluluk) ?>%) &middot;
                    <?= e((int) $kapasite['pasif_masa']) ?> masa pasif.
                </p>
                <div class="admin-bar mt-3" aria-hidden="true">
                    <span style="width: <?= e(min(100, $misafirDoluluk)) ?>%"></span>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="admin-ozet-kart admin-ozet-bos">
                <p class="admin-ozet-etiket">Şu an boş masa</p>
                <p class="admin-ozet-sayi"><?= e($simdiBosMasa) ?></p>
                <p class="small text-muted mb-0">Aktif <?= e($aktifMasa) ?> masadan, bu saatte onaylı kaydı olmayanlar.</p>
            </div>
        </div>
        <div class="col-md-4">
            <div class="admin-ozet-kart">
                <p class="admin-ozet-etiket">Akşam 19:00–21:00</p>
                <p class="admin-ozet-sayi"><?= e($aksamDoluMasa) ?></p>
                <p class="small text-muted mb-0">
                    Bugün 19:00–21:00 penceresiyle çakışan onaylı masa (yüzde değil).
                </p>
            </div>
        </div>
        <div class="col-md-4">
            <div class="admin-ozet-kart admin-ozet-onay">
                <p class="admin-ozet-etiket">7 gün onaylı</p>
                <p class="admin-ozet-sayi"><?= e($yediGunOnay) ?></p>
                <p class="small text-muted mb-0">Bugün dahil önümüzdeki 7 günde onaylı kayıt (yüzde değil, ham sayı).</p>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-5">
            <div class="kafe-kart h-100">
                <h2 class="h5 mb-3">Yaklaşan onaylılar</h2>
                <?php if ($yaklasanlar === []): ?>
                    <div class="kafe-bos-durum">
                        <span class="kafe-bos-ikon" aria-hidden="true"></span>
                        <strong>Sırada kimse yok</strong>
                        <p class="mb-0">Bugünden sonra bitmemiş onaylı rezervasyon bulunmuyor.</p>
                    </div>
                <?php else: ?>
                    <ul class="kafe-yaklasan list-unstyled mb-0">
                        <?php foreach ($yaklasanlar as $y): ?>
                            <li>
                                <span class="kafe-yaklasan-saat">
                                    <?= e(tarih_goster((string) $y['tarih'])) ?>
                                    ·
                                    <?= e(saat_goster((string) $y['baslangic_saati'])) ?>
                                </span>
                                <strong><?= e($y['masa_adi']) ?></strong>
                                <span><?= e($y['musteri_adi']) ?> · <?= e($y['kisi_sayisi']) ?> kişi</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-7">
    <div class="kafe-kart h-100">
        <h2 class="h5 mb-3">Bugünün rezervasyonları</h2>
        <?php if ($bugununKayitlari === []): ?>
            <div class="kafe-bos-durum">
                <span class="kafe-bos-ikon" aria-hidden="true"></span>
                <strong>Bugün henüz kayıt yok</strong>
                <p class="mb-0">Müşteri formundan gelen onaylı rezervasyonlar bu listede görünür.</p>
            </div>
        <?php else: ?>
            <p class="kafe-tablo-sayac mb-2"><?= e(count($bugununKayitlari)) ?> kayıt</p>
            <div class="table-responsive kafe-tablo-sar">
                <table class="table table-hover align-middle mb-0 kafe-tablo">
                    <thead>
                        <tr>
                            <th>Kod</th>
                            <th>Saat</th>
                            <th>Masa</th>
                            <th>Müşteri</th>
                            <th>Kişi</th>
                            <th>Durum</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bugununKayitlari as $kayit): ?>
                            <tr>
                                <td><code><?= e($kayit['rezervasyon_kodu']) ?></code></td>
                                <td>
                                    <?= e(saat_goster((string) $kayit['baslangic_saati'])) ?>
                                    &ndash;
                                    <?= e(saat_goster((string) $kayit['bitis_saati'])) ?>
                                </td>
                                <td><?= e($kayit['masa_adi']) ?></td>
                                <td><?= e($kayit['musteri_adi']) ?></td>
                                <td><?= e($kayit['kisi_sayisi']) ?></td>
                                <td><?= durum_rozeti((string) $kayit['durum']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
        </div>
    </div>
</div>

<?php
require __DIR__ . '/../partials/admin-footer.php';
