# POS Router for WooCommerce

Birden fazla sanal POS'u tek ödeme yönteminde toplayan WooCommerce eklentisi. Müşterinin kartına ve seçtiği taksite göre en düşük komisyonlu bankayı seçer, o bankaya ulaşılamazsa sıradakine geçer. Taksitlere isteğe bağlı vade farkı ekler ve ürün sayfasında taksit tablosu gösterir.

Depoda 3D Secure destekli iki sahte banka da var. Gerçek banka hesabı olmadan bütün ödeme akışı bilgisayarda denenebilir. İsteyen kendi iyzico sandbox anahtarıyla iyzico'yu üçüncü sağlayıcı olarak açabilir.

| Ürün sayfası | Kart formu | Bankanın 3D Secure sayfası |
|---|---|---|
| ![Ürün sayfasındaki taksit tablosu](docs/taksit-tablosu.jpg) | ![Vade farkı yazan taksit seçenekleriyle kart formu](docs/kart-formu.jpg) | ![SMS kodu isteyen sahte banka sayfası](docs/3d-secure.jpg) |

> Bu bir deneme projesidir, canlı mağazada kullanılmamalıdır. iyzico bağlantısı gerçek iyzico sandbox'ında denendi: ödeme sayfası, ön provizyon, çekim, iade ve bloke kaldırma çalışıyor.

## Çalıştırma

Yalnızca Docker gerekir.

```bash
docker compose up -d
docker compose logs -f worker   # "Mağaza hazır" yazınca kurulum bitmiştir
```

Mağaza http://localhost:8080 adresinde açılır. Yönetim paneli `/wp-admin` adresindedir, yerel kullanıcı bilgileri [.env.example](.env.example) dosyasında yazar.

### Test kartları

Son kullanma tarihi ileri bir tarih, CVC herhangi 3 rakam, SMS kodu `123456`.

| Kart | Banka | Sonuç |
|---|---|---|
| 4500 0001 0000 0006 | Mavi Banka | Onaylanır, 3 ve 6 taksit yapılabilir |
| 4500 0001 0000 0014 | Mavi Banka | Limit yetersiz |
| 5400 0002 0000 0003 | Yeşil Banka | Onaylanır, 3 ve 9 taksit yapılabilir |
| 5400 0002 0000 0011 | Yeşil Banka | Limit yetersiz |
| 4111 1111 1111 1111 | Diğer | Onaylanır, yalnızca tek çekim |

Sahte bankalar bu listenin dışındaki bütün kartları reddeder.

### Arıza denemesi

```bash
curl -d mode=down http://localhost:8091/_test/mode          # Mavi Banka kapanır
curl -d mode=capture_lost http://localhost:8091/_test/mode  # Para çekilir ama yanıt kaybolur
curl -d mode=normal http://localhost:8091/_test/mode
```

### iyzico sandbox

1. https://sandbox-merchant.iyzipay.com adresinde ücretsiz deneme hesabı açın.
2. `.env.example` dosyasını `.env` adıyla kopyalayıp `IYZICO_API_KEY` ve `IYZICO_SECRET_KEY` satırlarını doldurun. İkisi de `sandbox-` ile başlamalıdır. `.env` dosyası git'e eklenmez.
3. `docker compose up -d` komutunu yeniden çalıştırın.

Artık iki sahte bankanın kartı olmayan kartlar iyzico'ya gider, çünkü örnek mağazada en düşük tek çekim oranı ondadır. Müşteri kartını iyzico'nun sayfasında girer. [iyzico test kartları](https://docs.iyzico.com/en/add-ons/test-cards)

iyzico, WooCommerce'in kabul ettiği `aa@b.c` gibi uzantısı tek harfli e-posta adreslerini reddeder. Ödeme sayfası açılmazsa eklenti sıradaki bankaya geçer ve kart bilgilerini formda ister. Denerken siparişe gerçek biçimde bir e-posta yazın.

iyzico iadeyi mağazanın iyzico bakiyesinden yapar. Bakiye yetmezse iyzico iadeyi `5117` koduyla reddeder, bu sandbox hesabında da olabilir. Eklenti bu durumda yöneticiye paranın iade edilmediğini yazar.

## Nasıl çalışır?

```mermaid
sequenceDiagram
    participant M as Müşteri
    participant S as Mağaza
    participant B as Banka
    M->>S: Kartın ilk 8 hanesi
    S-->>M: Taksit seçenekleri
    M->>S: Seçilen taksit
    S->>B: Oturum aç (ulaşılamazsa sıradaki banka)
    S-->>M: Bankanın form adresi
    M->>B: Kart bilgisi ve SMS kodu
    B-->>M: İmzalı sonuç
    M->>S: İmzalı sonuç
    S->>S: İmza, sipariş ve tutar kontrolü
    S->>B: Parayı çek
    S-->>M: Sipariş tamam
```

iyzico'da kart bilgisi ve SMS kodu iyzico'nun sayfasında girilir, dönüşte yalnızca bir token gelir. Mağaza sonucu bu token ile iyzico'dan ister ve yanıtın imzasını doğrular.

### Önemli kararlar

- **Kart numarası mağazaya uğramaz.** Tarayıcı kart bilgisini doğrudan bankaya gönderir. Mağaza yalnızca ilk 8 haneyi görür.
- **Parayı yalnızca mağazanın çekim isteği hareket ettirir.** Oturum açmak para çekmediği için, banka yanıt vermezse başka bankaya geçmek güvenlidir.
- **"Bilinmiyor" ayrı bir sonuçtur.** Çekim isteği zaman aşımına uğrarsa para çekilmiş olabilir. Sipariş beklemeye alınır, yeni ödeme engellenir ve sonuç artan aralıklarla aynı bankaya sorulur.
- **Çift çekim iki yerde engellenir.** Sipariş bazlı MySQL kilidi aynı anda gelen banka dönüşlerini sıraya sokar. Her çekim ve iade bir idempotency anahtarı taşır, banka aynı anahtarı ikinci kez işlemez.
- **Banka dönüşünde çereze güvenilmez.** İstek başka siteden geldiği için `SameSite` kuralı oturum çerezini engelleyebilir. Güven yalnızca HMAC imzasından gelir.
- **iyzico'da ön provizyon kullanılır.** Normal ödeme formu parayı müşteri onayladığı anda çeker. Ön provizyonda tutar yalnızca bloke edilir, mağaza siparişi kontrol ettikten sonra çeker. Çekmekten vazgeçerse blokeyi kaldırır. iyzico ön provizyonda taksit önermediği için yalnızca tek çekim vardır.
- **iyzico'ya belirsiz işlem körlemesine tekrar gönderilmez.** Belgelerinde idempotency anahtarı yok. Bu yüzden önce ödemenin durumuna veya iade raporuna bakılır.
- **Vade farkı bankaya değil taksit sayısına bağlıdır.** Ödeme sırasında başka bankaya geçilse bile müşteri ekranda gördüğü tutarı öder. Tarayıcı bu tutarı geri gönderir, arada değiştiyse ödeme başlamaz.
- **Vade farkı siparişe çekimden sonra eklenir.** Müşteri 6 taksitten vazgeçip tek çekimle öderse siparişte fazladan ücret kalmaz. Tek çekime vade farkı tanımlanamaz.
- **Tutarlar kuruş cinsinden tam sayıdır.** Float kullanılmaz, taksitlerin toplamı her zaman sipariş tutarına eşittir.

### Klasörler

| Klasör | İçerik |
|---|---|
| `plugin/pos-router/src/Core` | WordPress'ten bağımsız ödeme mantığı |
| `plugin/pos-router/src/Provider` | Banka arayüzü (`PosProvider`), iyzico ve sahte banka istemcileri |
| `plugin/pos-router/src/WooCommerce` | Sipariş, ayar ekranı, REST API ve zamanlanmış görevler |
| `mock-bank` | 3D Secure destekli sahte banka |
| `docker` | Örnek mağaza kurulumu ve uçtan uca testler |

Yeni banka eklemek için `PosProvider` arayüzü uygulanır ve `Settings` sınıfına bağlanır.

## Testler

```bash
docker compose run --rm composer install
docker compose run --rm tests                                  # birim + entegrasyon
docker compose exec worker wp eval-file /docker/e2e.php        # uçtan uca, mağaza açıkken
```

iyzico sandbox testleri `.env` dosyasında anahtar varsa çalışır, yoksa atlanır. Ödeme sayfasını, ön provizyonu, çekimi, iadeyi ve bloke kaldırmayı gerçek sandbox'ta dener. Hesabın bakiyesi iadeye yetmezse iade testi atlanır.

Windows'ta Git Bash kullanıyorsanız son komutun başına `MSYS_NO_PATHCONV=1` ekleyin.

Uçtan uca testler eşzamanlı banka dönüşünü, kaybolan çekim yanıtını, kapalı bankayı, değiştirilmiş tutarı, vade farkını, ödeme sırasında iptali ve iadeyi kapsar.

## Eksikler

- Vade farkının KDV'sini ayırma: fark siparişe vergisiz ücret satırı olarak eklenir
- Webhook: müşteri SMS sonrası tarayıcıyı kapatırsa ödeme çekilmeden kalır, yeniden ödemesi gerekir. iyzico'da karttaki bloke, süresi dolana kadar durur
- İkiden fazla sanal POS için dinamik ayar ekranı

## Lisans

GPL-2.0-or-later
