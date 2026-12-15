<?php
declare(strict_types=1);

return [
    'fiyat-ve-promosyon' => [
        'title' => 'Fiyat ve promosyon',
        'articles' => [
            'trendyol-komisyon-tarifesi' => [
                'title' => 'Trendyol komisyon tarifesinde hangi fiyat bandı daha kârlı?',
                'description' => 'İki fiyat teklifini net sipariş kârı ve aynı toplam kâra ulaşmak için gereken satış adedi üzerinden karşılaştır.',
                'sections' => [
                    'Aynı perdeye iki fiyat teklifi' => 'Temsili bir perdede ürün maliyeti 250 ₺, kargo 65 ₺, diğer kesintiler 15 ₺. Satış fiyatı 600 ₺ ve komisyon %15 ise komisyon 90 ₺, sipariş sonucu 180 ₺ olur. 550 ₺ ve %12 teklifiyle komisyon 66 ₺’ye iner ama sipariş sonucu da 154 ₺’ye düşer. İki teklif aynı KDV bazında ve aynı giderlerle hesaplanmıştır.',
                    'Farkı kapatmak için kaç sipariş gerekir?' => 'Mevcut fiyatta 100 sipariş 18.000 ₺ bırakır. Aynı hedefi teklifin 154 ₺’lik sipariş sonucuna böl ve adedi yukarı yuvarla: 117 sipariş. Bu adet, teklifin hangi hacimde mevcut sonucu yakalayacağını gösterir.',
                    'Kendi teklifini nasıl kontrol edersin?' => 'Satıcı panelindeki fiyat ve komisyonu iki sütuna gir. Teklif kargo veya satıcı katkısını değiştiriyorsa gideri teklif sütununda güncelle. Adet eşiğini benzer bir satış dönemiyle karşılaştır.',
                ],
                'case' => [
                    'Mevcut sipariş kârı' => '180 ₺',
                    'Teklifte sipariş kârı' => '154 ₺',
                    'Aynı kâr için gereken adet' => '117 sipariş',
                ],
                'checklist' => [
                    'Satıcı panelinde ürünün teklif satırını seç. Mevcut ve önerilen fiyatı kendi komisyon oranıyla ayrı kaydet.',
                    'Teklif fiyatında kargo veya kampanya katkısı değişiyorsa ikinci hesabı o tutarlarla güncelle.',
                    'Gereken sipariş adedini benzer bir dönemle karşılaştır. Stok veya sevkiyat kapasitenin bu adedi karşılayıp karşılamadığına bak.',
                ],
                'sources' => [
                    'urun-komisyon-tarifeleri' => 'Ürün Komisyon Tarifeleri',
                    'komisyon-tutari-hesaplama' => 'Komisyon Tutarı Hesaplama',
                ],
                'next_step' => 'ornek',
            ],
            'trendyol-plus-komisyon-tarifesi' => [
                'title' => 'Trendyol Plus komisyon teklifi hangi fiyatta avantajlı?',
                'description' => 'Plus teklifini mevcut fiyatla karşılaştırırken komisyon farkını ve sipariş başına kalan tutarı aynı tabloda gör.',
                'sections' => [
                    'Komisyon farkını sipariş tutarına çevir' => 'Temsili bir koltuk örtüsünde satış 800 ₺, komisyon %18 ve diğer sipariş giderleri 470 ₺ ise 186 ₺ kalır. 760 ₺ satış ve %14 komisyon teklifinde aynı giderlerle 183,60 ₺ kalır. Komisyon düşmesine rağmen ikinci teklif siparişte 2,40 ₺ daha az bırakır.',
                    'Uygulama kapsamını kontrol et' => 'Satıcı panelinde teklifin hangi ürün ve siparişler için tanımlandığına, fiyat aralığına ve geçerli tarihlere bak. Teklif kapsamındaki satışları aynı dönemdeki diğer satışlarla ayrı izle. Böylece sonucu yalnızca teklifin etkilediği siparişler üzerinden değerlendirebilirsin.',
                    'Kararı hangi rakamla verirsin?' => 'Her teklif için sipariş kârını hesapla. Daha düşük birim kâr varsa, mevcut toplam kârı korumak için gereken sipariş adedini benzer dönemdeki gerçekleşen adetle karşılaştır.',
                ],
                'sources' => [
                    'plus-komisyon-tarifeleri' => 'Plus Komisyon Tarifeleri',
                    'plus-komisyon-tarifeleri-raporu' => 'Plus Komisyon Tarifeleri Raporu',
                ],
                'next_step' => 'hesap',
            ],
            'trendyol-avantajli-urun-etiketi-karlilik' => [
                'title' => 'Avantajlı Ürün Etiketi için fiyat düşürmek kârlı mı?',
                'description' => 'Etiket için önerilen fiyatı ürününün başabaş fiyatıyla karşılaştır ve her siparişte ne kadar kalacağını hesapla.',
                'sections' => [
                    'Önce başabaş fiyatını bul' => 'Örnek bir üründe komisyon dışındaki toplam maliyet 300 ₺, komisyon %20 olsun. Komisyonun satış fiyatı üzerinden ve tüm tutarların aynı bazda hesaplandığı bu örnekte başabaş fiyatı 300 ÷ 0,80 = 375 ₺. 400 ₺ fiyat sipariş başına 20 ₺ bırakır.',
                    'Etiket teklifiyle birlikte kargoyu da kontrol et' => 'Teklif fiyatı değişince kargo tutarın da değişiyorsa gideri yeniden yaz. Mevcut fiyata ait kargoyu yeni fiyata otomatik taşımak, iki teklif arasındaki farkı olduğundan küçük gösterebilir.',
                    'Etiketin sonucunu nasıl ölçersin?' => 'Ürünün fiyat, satış adedi ve iade sonucunu benzer iki dönemde karşılaştır. Fiyat değişikliğinin yanında reklam bütçesi veya stok da değiştiyse değerlendirmene bu farkları ekle.',
                ],
                'sources' => [
                    'avantajli-urun-etiketleri' => 'Avantajlı Ürün Etiketleri',
                ],
                'next_step' => 'hesap',
            ],
            'trendyol-flas-urun-karlilik' => [
                'title' => 'Trendyol Flaş Ürünler’e katılmadan önce kâr nasıl hesaplanır?',
                'description' => 'Flaş fiyatında kalan sipariş kârını ve kampanya boyunca kaç satışla hedefini yakalayacağını hesapla.',
                'sections' => [
                    'Kampanya gününün hedefini adetle kur' => 'Normal fiyatta 30 satışın her biri 80 ₺ bırakıyorsa toplam 2.400 ₺ kâr oluşur. Flaş fiyatında sipariş başına 50 ₺ kalıyorsa aynı hedef için 48 satış gerekir. Karşılaştırmayı aynı ürün ve benzer uzunluktaki dönem için yap.',
                    'Stok ve kargo planını hesaba kat' => '48 satış için hazır stok veya sevkiyat kapasiten yoksa toplam kâr hedefini yalnızca indirimle yakalamak zorlaşır. Kampanya fiyatı için komisyonu, kargoyu ve varsa ek giderleri ayrı ayrı güncelle.',
                    'Sonuç ekranında neyi karşılaştır?' => 'Kampanya bittiğinde gerçekleşen birim kârı ve toplam kârı hesapla. Yüksek satış adedinin tek başına yeterli olup olmadığı ancak aynı maliyet kalemleriyle karşılaştırınca anlaşılır.',
                ],
                'sources' => [
                    'flas-urunler' => 'Flaş Ürünler',
                    'flas-urunler-raporu' => 'Flaş Ürünler Raporu',
                ],
                'next_step' => 'hesap',
            ],
            'trendyol-kupon-sepet-indirimi-karlilik' => [
                'title' => 'Trendyol kuponu ve sepet indirimi kârı nasıl etkiler?',
                'description' => 'Sepette görünen toplam indirim ile satıcının üstlendiği tutarı ayır ve sipariş etkisini örnekle hesapla.',
                'sections' => [
                    'Satıcıya yansıyan tutarı kullan' => 'Temsili 500 ₺’lik siparişte satıcıya yansıyan kupon katkısı 30 ₺, ikinci indirim katkısı 20 ₺ ise satıcı katkısı toplam 50 ₺. Örnek hesapta satıcıya kalan satış tutarını, komisyon ve diğer giderlerden önce 450 ₺ olarak izleyebilirsin.',
                    'Aynı indirimi iki kez düşme' => 'Sipariş raporunda satış tutarı katkı düşülmüş olarak görünüyorsa aynı katkıyı ayrıca gider yazma. Komisyon matrahını ve indirimlerin uygulanma sırasını ilgili işlemdeki hesap üzerinden doğrula.',
                    'Tek ürün yerine sepeti de incele' => 'Kupon birden fazla ürüne uygulanıyorsa ürün başına marjı hesaplarken katkının hangi satırlara nasıl dağıtıldığını kontrol et. Bir üründe görülen kayıp sepet toplamında farklı bir sonuç verebilir.',
                ],
                'sources' => [
                    'kuponlar' => 'Kuponlar',
                    'indirimlerin-uygulanma-sirasi' => 'İndirimlerin Uygulanma Sırası',
                    'kupon-raporu' => 'Kupon Raporu',
                ],
                'next_step' => 'hesap',
            ],
            'trendyol-kampanya-en-dusuk-satis-fiyati' => [
                'title' => 'Trendyol kampanyasında en düşük kârlı satış fiyatı nasıl bulunur?',
                'description' => 'Sabit sipariş giderlerinden ve hedef kazançtan başlayarak kabul edebileceğin en düşük kampanya fiyatını hesapla.',
                'sections' => [
                    'Gideri ve hedefi aynı hesapta topla' => 'Komisyon dışındaki sabit sipariş gideri 280 ₺, hedef kazanç 40 ₺ ve komisyon %20 ise temsili en düşük fiyat (280 + 40) ÷ 0,80, yani 400 ₺’dir. Bu model komisyonun satış fiyatı üzerinden hesaplandığı ve başka bir oransal kesinti olmadığı varsayımıyla çalışır.',
                    'Fiyat değiştiğinde gider değişiyorsa hesabı yenile' => 'Kargo, satıcı katkısı veya komisyon oranı belli bir fiyat aralığında değişiyorsa her aralığı kendi girdileriyle hesapla. Önerilen fiyatın gerçekten o aralık içinde kaldığını kontrol et.',
                    'Başvurmadan önce sonucu sınat' => 'Birbiriyle yakın üç fiyatı dene. En düşük fiyat, hedef kâra ulaşan ve teklifin şartlarını karşılayan ilk adaydır. Sonucu satış potansiyeli ve eldeki stokla birlikte değerlendir.',
                ],
                'sources' => [
                    'kampanyalara-nasil-katilirim' => 'Kampanyalara Nasıl Katılırım?',
                    'kampanya-raporu' => 'Kampanya Raporu',
                    'indirim-raporu' => 'İndirim Raporu',
                ],
                'next_step' => 'hesap',
            ],
        ],
    ],
    'iade-ve-kargo' => [
        'title' => 'İade ve kargo',
        'articles' => [
            'trendyol-iade-kargo-zarari' => [
                'title' => 'Trendyol iadesinde sipariş başına ne kadar zarar ediyorum?',
                'seo_title' => 'Trendyol İade Kargo Bedeli ve Zarar Hesaplama',
                'description' => 'İadeye dönen bir siparişte kargo, geri dönen komisyon ve yeniden satılabilir stok üzerinden maliyet hesabı yap.',
                'sections' => [
                    'Yeniden satılabilir bir ürün örneği' => 'Temsili bir koltuk örtüsü iadesinde satışın ve komisyonun tamamı ters kayda alınmış, ürün yeniden satılabilir durumda olsun. Ekstrede 65 ₺ gidiş ve 58 ₺ dönüş kargosu, mağaza kayıtlarında ayrıca 12 ₺ paketleme gideri kaldıysa iade sonucu 135 ₺ kayıptır.',
                    'Ürün hasarlı dönerse ne değişir?' => 'Örtünün ürün maliyeti 350 ₺ ise ve ürün tamamen satılamaz durumdaysa örnek kayıp 485 ₺ olur. Ürün tekrar stoğa girebiliyorsa maliyetin tamamını iade zararı olarak bir kez daha yazma.',
                    'İade kargo bedelini nereden kontrol edersin?' => 'Gerçek iade kargo bedelini kargo faturasındaki taşıma kaydından kontrol et. Sipariş veya paket numarasıyla satış ters kaydını, komisyon hareketini ve varsa iki yönün kargosunu eşleştir. İzlediğin ekstre ile kargo faturasında aynı kesinti görünüyorsa tek defa say.',
                    'İade maliyetini satış dönemine nasıl yayarsın?' => 'Örnek olarak 100 gönderinin 8’i geri dönüyor ve her tamamlanmış iade ortalama 135 ₺ kayıp bırakıyorsa toplam iade kaybı 1.080 ₺, gönderilen sipariş başına etkisi 10,80 ₺ olur. Bu ortalamayı marj planında kullan. Açık iadeleri tamamlananlardan ayır ve hasarlı dönüşlerin maliyetini ayrıca izle.',
                ],
                'case' => [
                    'Ürün yeniden satılabilir' => '135 ₺ kayıp',
                    'Ürün satılamaz' => '485 ₺ kayıp',
                ],
                'checklist' => [
                    'Sipariş ve paket numarasıyla satış ve iade hareketlerini eşleştir. Satışın ve komisyonun ne kadarının ters kayda alındığını kontrol et.',
                    'Gidiş ve dönüş kargosu aynı faturadaysa iki satırı ayır. Aynı gideri hem ödeme hareketinden hem faturadan toplama.',
                    'Ürün yeniden satılabiliyorsa stoğa dönüşü kaydet. Satılamıyorsa geri kazanabildiğin tutarı maliyetten düş.',
                ],
                'sources' => [
                    'iadelerde-komisyon' => 'İadelerde Komisyon',
                    'iade-surecleri' => 'İade Süreçleri',
                    'kargo-faturalari' => 'Kargo Faturaları',
                ],
                'next_step' => 'magaza',
            ],
            'trendyol-kargo-baremi-karlilik' => [
                'title' => 'Trendyol kargo baremi hangi siparişte kârı değiştirir?',
                'description' => 'Satış fiyatıyla birlikte değişen kargo tutarını iki sipariş senaryosuna girerek kâr farkını kontrol et.',
                'sections' => [
                    'İki fiyat ve iki kargo tutarı' => 'Temsili olarak 299 ₺ fiyatta 49 ₺, 319 ₺ fiyatta 74 ₺ kargo varsayalım. Sadece satış ve kargo farkına bakınca satış 20 ₺ artarken kargo 25 ₺ artar. Komisyon farkı eklenmeden önce ikinci siparişten 5 ₺ daha az kalır.',
                    'Örnek tutarları kendi mağazandan al' => 'Kargo uygulamasının koşullarını Trendyol’daki güncel açıklamadan, ilgili tutarı ise mağazandaki işlem veya tarife kaydından kontrol et. Paketin ölçüsü, taşıyıcı veya sipariş koşulları değiştiğinde tek bir kargo varsayımına dayanma.',
                    'Fiyat ekranında nasıl denersin?' => 'İki fiyatı ayrı sütuna, her fiyat için beklenen kargo tutarını ilgili sütuna gir. Ardından komisyon, ürün maliyeti ve diğer giderlerle birlikte toplam farkı karşılaştır.',
                ],
                'sources' => [
                    'kargo-baremi-uygulamasi' => 'Kargo Baremi Uygulaması',
                    'kargo-faturalari' => 'Kargo Faturaları',
                ],
                'next_step' => 'hesap',
            ],
            'trendyol-iptal-ve-iade-karlilik' => [
                'title' => 'Trendyol’da iptal ve iadenin kâra etkisi nasıl ayrılır?',
                'description' => 'Gönderilmeden iptal edilen siparişi teslimattan sonra dönen iade ile aynı maliyet varsayımıyla değerlendirme.',
                'sections' => [
                    'Gönderimden önce iptal edilen sipariş' => 'Temsili ilk sipariş sevk edilmeden iptal olsun. Satış ters kayda alınmış ve kargo, paketleme ya da başka bir masraf oluşmamışsa sipariş sonucu 0 ₺. Satış hiç tamamlanmadığı için bu tutarı başarılı sipariş cirosuna ekleme.',
                    'Sevk sonrası gelen iade' => 'Temsili ikinci siparişte ürün tekrar satılabilir, satış ve komisyon ters kayda alınmış, ekstrede 65 ₺ gidiş ve 60 ₺ dönüş kargosu kalmış olsun. Bu senaryoda 125 ₺ kayıp vardır; ayrıca belgelenen gider varsa ekle.',
                    'Operasyon raporunda nasıl takip edilir?' => 'Sipariş durumu, sevk tarihi ve finansal hareketi eşleştir. İptal ile iadeyi iki ayrı başlıkta izlemek, sevk öncesi sorunlarla teslimat sonrası maliyeti ayırabilmeni sağlar.',
                ],
                'sources' => [
                    'satici-paneli-siparis-statuleri' => 'Satıcı Paneli Sipariş Statüleri',
                    'trendyol-tarafindan-yapilan-siparis-iptali' => 'Trendyol Tarafından Yapılan Sipariş İptali',
                    'trendyol-iade-sureci' => 'Trendyol İade Süreci',
                ],
                'next_step' => 'magaza',
            ],
        ],
    ],
    'reklam' => [
        'title' => 'Reklam',
        'articles' => [
            'trendyol-reklam-karliligi' => [
                'title' => 'Trendyol reklamı satış getiriyor ama kâr bırakıyor mu?',
                'seo_title' => 'Trendyol Reklam Kârlılığı ve Başa Baş ROAS Hesabı',
                'description' => 'Reklam öncesi sipariş kârından başlayarak sipariş başına başabaş reklam maliyetini hesapla.',
                'sections' => [
                    'Önce reklamsız siparişin ne bıraktığını bul' => 'Bir örtü siparişi reklam hariç tüm giderlerden sonra 70 ₺ bırakıyorsa, örnekte sipariş başına başabaş reklam maliyeti 70 ₺’dir. 600 ₺ harcama karşılığında 10 sipariş geldiğinde reklam maliyeti sipariş başına 60 ₺ olur.',
                    'Ciro ile kârı ayrı takip et' => 'Bu temsili kampanyada ücret sonrası 10 × (70 − 60) = 100 ₺ kalır. İadeler veya başka giderler varsa sonuç değişir. Reklamdan gelen ciroyu tek başına sipariş kârı gibi okumak, bütçenin gerçek etkisini göstermez.',
                    'Başa baş ROAS nasıl hesaplanır?' => 'Örnek sipariş cirosu 350 ₺ ve reklam öncesi sipariş kârı 70 ₺ ise aynı ciro bazında başa baş ROAS 350 ÷ 70, yani 5 kattır. Bu örnekte 10 siparişin cirosu 3.500 ₺, reklam harcaması 600 ₺ ise gerçekleşen ROAS yaklaşık 5,83 kattır. İade etkisi, ürün karması veya ölçüm dönemi değiştiğinde eşiği yeniden hesapla.',
                    'Raporda aynı dönemi karşılaştır' => 'Harcama, reklama atfedilen siparişler ve iade kayıtları için aynı tarih aralığını seç. Ürünlerin marjı farklıysa hesabı ürün düzeyinde yap ve sonra toplamı karşılaştır.',
                ],
                'case' => [
                    'Başabaş reklam maliyeti' => '70 ₺ / sipariş',
                    'Gerçekleşen maliyet' => '60 ₺ / sipariş',
                    'Örnek kampanya sonucu' => '100 ₺ kâr',
                ],
                'checklist' => [
                    'Reklamdan önce ürünün kârını, komisyonu ve kargoyu sipariş başına kaydet.',
                    'Aynı tarih aralığındaki reklam harcamasını ve reklama atfedilen siparişleri al. Bekleyen iadeleri işaretle.',
                    'Sipariş maliyeti başabaş tutarına yaklaşıyorsa bütçeyi artırmadan önce hangi ürünlerin marjı düşürdüğünü incele.',
                ],
                'sources' => [
                    'urun-reklamlari' => 'Ürün Reklamları',
                    'reklam-raporlari' => 'Reklam Raporları',
                    'indirimli-urunlerde-reklam-cirosu-hesaplama' => 'İndirimli Ürünlerde Reklam Cirosu Hesaplama',
                ],
                'next_step' => 'magaza',
            ],
            'trendyol-reklam-cirosu-net-kar-karsilastirma' => [
                'title' => 'Trendyol reklamında hangi ürün gerçekten para kazandırıyor?',
                'description' => 'Aynı reklam cirosuna ulaşan iki ürünün, reklam sonrasında kâra katkısını karşılaştır.',
                'sections' => [
                    'Aynı ciro, farklı sipariş marjı' => 'İki ürün de 4.000 ₺ reklam cirosu ve 10 sipariş üretsin. A ürünü reklam öncesinde sipariş başına 80 ₺, B ürünü 45 ₺ bırakıyor. Her iki ürünün reklam gideri 500 ₺ ise A ürününden 300 ₺ kalır, B ürünü 50 ₺ zarar eder.',
                    'Bütçeyi neye göre taşırsın?' => 'Önce reklam öncesi sipariş marjını ölç. Sonra harcamayı ve ilgili satışları eşleştir. B ürününün sorunu yüksek reklam maliyeti, düşük ürün marjı veya ikisinin birlikte etkisi olabilir.',
                    'Raporu ne sıklıkla değerlendirirsin?' => 'Bir dönem seçip aynı dönemde iki ürünü kontrol et. Açık iadeler ve kampanya fiyatı değişiklikleri varsa bunları not et. Ürün, kategori veya mağaza kıyası yaparken maliyet kapsamını aynı tut.',
                ],
                'sources' => [
                    'reklam-raporlari' => 'Reklam Raporları',
                    'reklam-hesap-hareketleri' => 'Reklam Hesap Hareketleri',
                    'olusturulan-reklamlar' => 'Oluşturulan Reklamlar',
                ],
                'next_step' => 'magaza',
            ],
        ],
    ],
    'finans' => [
        'title' => 'Finans',
        'articles' => [
            'trendyol-hakedis-ciro-net-kar-farki' => [
                'title' => 'Trendyol hakedişi, ciro ve net kâr arasındaki fark nedir?',
                'seo_title' => 'Trendyol Hakediş Hesaplama: Ciro ve Net Kâr Farkı',
                'description' => 'Satış cirosundan hesaba yansıyan hakedişe ve ürün maliyeti sonrası kâra aynı örnek üzerinden ulaş.',
                'sections' => [
                    'Üç tutarı aynı örnekte gör' => 'Temsili bir dönemde satış toplamı 10.000 ₺, hakedişe yansıyan kesintiler 2.200 ₺ ise 7.800 ₺ hakediş kalır. Ekstrede yer almayan ürün maliyetleri 4.700 ₺ ve ayrıca ödediğin reklam 600 ₺ ise, bu sadeleştirilmiş örnekte işletme sonucu 2.500 ₺.',
                    'Aynı gideri iki kere çıkarma' => 'Reklam veya kargo zaten hakedişte düşülmüşse, aynı hareketi ayrıca gider yazma. Cari hesap satırlarını kontrol et ve bağımsız ödediğin giderleri ayır. Ödeme günü ile satış dönemini de ayrı takip et.',
                    'Tutarlar uyuşmuyorsa nereden başlarsın?' => 'Bir ödeme dönemi ve onunla eşleşen işlemleri seç. İadeleri, açık işlemleri ve dönem farklarını işaretle. Daha sonra sipariş maliyetlerini ekleyerek paranın yatmasıyla işin kârının neden farklı göründüğünü izle.',
                    'Hakediş kontrolü için bir tablo aç' => 'Sipariş veya paket numarası, satış tarihi, ödeme tarihi, işlem türü, ekstre tutarı ve ürün maliyeti sütunlarını ayır. Örneğin satış bu hafta, ilgili ödeme sonraki hafta ise iki tarih aynı kayıtta kalır. Böylece haftalık nakit toplamıyla satılan ürünlerin kârlılığını ayrı karşılaştırabilirsin.',
                ],
                'case' => [
                    'Dönem satış cirosu' => '10.000 ₺',
                    'Örnek hakediş' => '7.800 ₺',
                    'Örnek işletme sonucu' => '2.500 ₺',
                ],
                'checklist' => [
                    'Satış dönemi ile banka ödeme tarihini ayrı sütunlarda tut. Ödeme raporunu aynı işlem grubu üzerinden eşleştir.',
                    'Cari hesap ekstresindeki kesintileri işaretle. Dışarıdan ödediğin reklam veya diğer giderleri ayrı ekle.',
                    'Maliyeti eksik barkodları tamamlayıp dönem sonucunu yeniden hesapla.',
                ],
                'sources' => [
                    'trendyoldan-alacaginiz-odemeler-hakedis' => 'Trendyol’dan Alacağınız Ödemeler (Hakediş)',
                    'cari-hesap-ekstresi' => 'Cari Hesap Ekstresi',
                    'mutabakat' => 'Mutabakat',
                ],
                'next_step' => 'magaza',
            ],
            'trendyol-komisyon-hizmet-bedeli-ayrimi' => [
                'title' => 'Trendyol komisyonu ve hizmet bedeli sipariş kârında nasıl ayrılır?',
                'description' => 'Komisyon, hizmet bedeli ve kargoyu aynı siparişte ayrı takip ederek kâr sapmasının kaynağını bul.',
                'sections' => [
                    'Kalemleri ayrı yaz' => 'Temsili 500 ₺ satışta komisyon 80 ₺, hizmet bedeli 12 ₺, kargo 55 ₺ ve maliyet 250 ₺ ise 103 ₺ kalır. Tutarlar sadece örnek amaçlıdır. Mağazanda görünen kesintilerin adını ve tutarını kendi finansal hareketlerinden al.',
                    'Fatura toplamı ile sipariş satırını karıştırma' => 'Bir faturada birden fazla sipariş ya da farklı dönemden hareket varsa toplamı tek ürüne yükleme. Sipariş ve paket numarasıyla eşleştirilmiş satırı kullan veya dağıtım varsayımını ayrıca kaydet.',
                    'Sapmanın kaynağını nasıl bulursun?' => 'Beklenen ve gerçekleşen komisyonu yan yana yaz. Sonra hizmet bedeli, kargo ve diğer giderleri aynı sırayla kontrol et. Aradaki farkın hangi kalemde oluştuğunu gördüğünde sonraki fiyat hesabını güncelleyebilirsin.',
                ],
                'sources' => [
                    'komisyon-faturalari-nedir' => 'Komisyon Faturaları Nedir?',
                    'platform-hizmet-bedeli' => 'Platform Hizmet Bedeli',
                    'trendyol-komisyonlari' => 'Trendyol Komisyonları',
                ],
                'next_step' => 'hesap',
            ],
            'trendyol-siparis-karindan-magaza-net-karina' => [
                'title' => 'Trendyol sipariş kârı mağaza net kârına nasıl bağlanır?',
                'description' => 'Siparişlerin bıraktığı toplam tutarı dönem giderleri ve iade sonuçlarıyla birleştir.',
                'sections' => [
                    'Önce sipariş sonuçlarını topla' => 'Temsili bir ayda sipariş bazlı sonuçların toplamı 24.000 ₺ olsun. Bu hesapta yer almayan 4.000 ₺ reklam, 1.100 ₺ iade kaynaklı kayıp ve 900 ₺ diğer işletme gideri çıkarıldığında örnek mağaza sonucu 18.000 ₺ olur.',
                    'Hangi giderin zaten hesapta olduğunu belirle' => 'İade hareketleri veya reklam payı sipariş sonuçlarına eklenmişse dönem toplamından ikinci kez çıkarma. İade giderini hangi tarihe kaydettiğin de aylar arası karşılaştırmayı etkiler.',
                    'Eksik maliyeti ayrı izle' => 'Maliyeti girilmemiş siparişleri raporda işaretle. Bu kayıtlar kapanmadan görünen toplamı tamamlanmış dönem sonucu gibi kullanma. Maliyet listesi güncellendiğinde karşılaştırmayı aynı tarih aralığında tekrarla.',
                ],
                'sources' => [
                    'trendyolda-finansal-surec' => 'Trendyol’da Finansal Süreç',
                    'satis-raporu' => 'Satış Raporu',
                    'cari-hesap-ekstresi' => 'Cari Hesap Ekstresi',
                ],
                'next_step' => 'magaza',
            ],
        ],
    ],
    'urun-maliyeti-ve-raporlar' => [
        'title' => 'Ürün maliyeti ve raporlar',
        'articles' => [
            'trendyol-perde-maliyeti-excel' => [
                'title' => 'Trendyol perde ürünlerinde toplu maliyet Excel’i nasıl hazırlanır?',
                'description' => 'Perde varyantlarında eni, pile oranını ve işçiliği ürün barkoduna bağlayan bir maliyet tablosu kur.',
                'sections' => [
                    'Örnek perde maliyeti' => 'Bitmiş eni 150 cm olan bir tül için pile oranı 2,7 ve kumaş maliyeti metre başına 45 ₺ olsun. Örnekte 1,5 × 2,7 = 4,05 metre kumaş gerekir. Dikiş ürün başına 15 ₺ ise örnek ürün maliyeti 197,25 ₺ olur.',
                    'Excel’de hangi sütunlar olmalı?' => 'Barkod, model kodu, bitmiş en, pile oranı, metre fiyatı, dikiş maliyeti ve toplam maliyet sütunlarını tut. Pilesiz ürünlerde kendi üretim yöntemine uygun katsayıyı gir. Dikiş metre üzerinden ücretleniyorsa formülü buna göre düzenle.',
                    'Toplu işlemden önce üç örnek seç' => 'Bir dar, bir geniş ve bir pilesiz varyantı elle kontrol et. Aynı model altında farklı barkodların maliyetini ayrı hesapla. Özellikle barkod başındaki sıfırların kaybolmaması için sütunu metin olarak tut.',
                ],
                'sources' => [
                    'excel-urun-girisi' => 'Excel Ürün Girişi',
                    'excel-yukleme-islemleri' => 'Excel Yükleme İşlemleri',
                    'urun-girisinde-barkodla-ilgili-sikca-sorulan-sorular' => 'Ürün Girişinde Barkodla İlgili Sık Sorulan Sorular',
                ],
                'next_step' => 'magaza',
            ],
            'trendyol-en-cok-satan-ve-en-cok-kazandiran-urun' => [
                'title' => 'Trendyol’da en çok satan ürün, en çok kazandıran ürün mü?',
                'description' => 'Ürünleri adet, satış cirosu ve toplam sipariş kârı üzerinden ayrı ayrı sırala.',
                'sections' => [
                    'İki ürünü aynı dönemde karşılaştır' => 'Temsili ilk ürün 120 adet satıyor ve sipariş başına 25 ₺ bırakıyor. İkinci ürün 70 adet satıyor ve sipariş başına 60 ₺ bırakıyor. İlk ürün toplam 3.000 ₺, ikinci ürün 4.200 ₺ kazandırıyor.',
                    'Ürün sıralamasını kararına göre seç' => 'Stok planı için satış adedi, satış performansı için ciro, reklam veya fiyat kararı için kâra katkı daha doğrudan bir veri olabilir. Ürünler arasında iade ve kargo farkı varsa bu kalemleri de aynı yönteme dahil et.',
                    'Raporu yanıltabilecek boşlukları bul' => 'Önce eksik ürün maliyetlerini ve barkod eşleşmelerini kontrol et. Kâra göre sıralamaya geçmeden önce tüm ürünlerde aynı tarih aralığını ve aynı maliyet kapsamını kullandığından emin ol.',
                ],
                'sources' => [
                    'satis-raporu' => 'Satış Raporu',
                    'urun-performansim' => 'Ürün Performansım',
                    'siparis-dagilim-raporu' => 'Sipariş Dağılım Raporu',
                ],
                'next_step' => 'magaza',
            ],
            'trendyol-ciro-artarken-kar-neden-duser' => [
                'title' => 'Trendyol’da ciro artarken mağaza kârı neden düşer?',
                'description' => 'Günler arasındaki satış adedi, ürün karması ve sipariş marjı değişimini aynı raporda incele.',
                'sections' => [
                    'İki günün örnek hesabı' => 'İlk gün 30 sipariş, 15.000 ₺ ciro ve sipariş başına 100 ₺ kârla 3.000 ₺ bırakıyor. İkinci gün 40 sipariş, 18.000 ₺ ciro ve sipariş başına 60 ₺ kârla 2.400 ₺ bırakıyor. Ciro artışı, ortalama sipariş kârındaki düşüşü telafi edemiyor.',
                    'Farkı hangi kalem oluşturdu?' => 'Benzer saat aralıklarında ürün karmasını, indirimli sipariş payını, komisyonu ve kargoyu karşılaştır. Reklamı ayrı izliyorsan aynı günün harcamasını da dönem karşılaştırmasına kat.',
                    'Sonucu fiyat kararına bağla' => 'Fark tek üründe yoğunlaşıyorsa önce o ürünün kampanya fiyatını ve maliyetini kontrol et. Birden fazla üründe görünüyorsa dönem giderleri veya kargo gibi ortak kalemleri incelenmek üzere ayır.',
                ],
                'sources' => [
                    'genel-performansim' => 'Genel Performansım',
                    'satis-raporu' => 'Satış Raporu',
                    'operasyon-performans-raporu' => 'Operasyon Performans Raporu',
                ],
                'next_step' => 'magaza',
            ],
        ],
    ],
    'magaza-baglantisi' => [
        'title' => 'Mağaza bağlantısı',
        'articles' => [
            'trendyol-magazasi-coviscaya-nasil-baglanir' => [
                'title' => 'Trendyol mağazası Covisca’ya nasıl bağlanır?',
                'description' => 'Trendyol mağaza bilgilerini Covisca’ya ekle, senkronizasyon durumunu kontrol et ve ilk sipariş kârlılığına ulaş.',
                'sections' => [
                    'Bağlamadan önce hangi bilgileri hazırla?' => 'Trendyol Satıcı Paneli’ndeki entegrasyon bilgileri bölümünden kendi mağazanın satıcı kimliğini ve API bilgilerini kontrol et. Bu bilgileri yalnızca kendi yetkili hesabında ve Covisca’daki bağlantı formunda kullan.',
                    'Bağlantıdan sonra neyi kontrol et?' => 'Covisca’da Trendyol entegrasyonunu ekle ve bağlantı durumunu kontrol et. Ürünleri ve siparişleri gördüğünde birkaç barkodu mağazandaki kayıtlarla eşleştir. Aktarım devam ediyorsa raporu tamamlanmış veri gibi yorumlama.',
                    'İlk kâr raporunu nasıl okursun?' => 'Ürün maliyetlerini tek tek ya da Excel üzerinden ekle. Mağaza Özeti’nde bir siparişin satış, komisyon, kargo ve ürün maliyeti satırlarını incele. Bir maliyet eksikse önce ilgili ürün kaydını tamamla ve raporu yeniden kontrol et.',
                ],
                'sources' => [
                    'satici-paneli-entegrasyon-bilgileri' => 'Satıcı Paneli Entegrasyon Bilgileri',
                    'entegrasyon-hakkinda-sikca-sorulan-sorular' => 'Entegrasyon Hakkında Sık Sorulan Sorular',
                ],
                'next_step' => 'magaza',
            ],
        ],
    ],
];
