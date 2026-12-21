=== Calmfox Watch ===
Contributors: calmfox
Tags: monitoring, uptime, health, security, updates
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.14.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Monitoring wnętrza WordPressa dla Calmfox Watch: zdrowie usług, higiena bezpieczeństwa i historia aktualizacji.

== Description ==

Wtyczka łączy Twoją stronę z panelem Calmfox Watch (watch.calmfox.net):

* **Zdrowie usług** — baza danych, miejsce na dysku, połączenie z serwerem poczty (SMTP), harmonogram WP-Cron, cache obiektowy (Redis/Memcached), Elasticsearch (ElasticPress). Wyniki publikuje sekretny endpoint odpytywany przez monitoring; awaria usługi otwiera incydent w panelu.
* **Higiena bezpieczeństwa** — proste, uczciwe sprawdzenia konfiguracji (sole, edytor plików, XML-RPC, uprawnienia plików, wersja PHP, zaległe aktualizacje). To NIE jest audyt bezpieczeństwa ani skaner malware.
* **Historia aktualizacji** — każda aktualizacja core/wtyczek/motywów z wersją przed i po, zbierana od instalacji wtyczki. W panelu spina się z osią incydentów („co się zmieniło przed awarią").
* **Ochrona koszyka i formularzy** (moduły do włączenia, pakiety płatne): po włączeniu modułu wtyczka wpina się w ten proces. Mały skrypt zgłasza błędy JavaScript i nieudane żądania na jego stronach, a liczniki po stronie serwera pilnują, czy klienci dodają do koszyka, składają zamówienia i czy formularze wysyłają pocztę. W panelu proces staje się osobnym obserwowanym elementem: zepsuty koszyk przy działającej stronie otwiera zdarzenie z nazwą błędu i skryptu, który pojawił się niedawno.
* **Komentarze** (moduł do włączenia, pakiety płatne): liczba nowych komentarzy z podziałem na opublikowane, oczekujące na moderację i oznaczone jako spam, porównywana ze zwykłym poziomem strony. Nadmierny przyrost, typowy dla zalewu spamu towarzyszącego atakom, otwiera zdarzenie w panelu.
* **Konto Free od ręki** — aktywacja wprost z wtyczki, logowanie linkiem z e-maila, bez hasła.

Własne usługi (RabbitMQ, kolejki, inne demony) dorzucisz filtrem `calmfox_watch_health_checks` — przykład w kodzie wtyczki.

= Prywatność =
Wtyczka wysyła do Calmfox wyłącznie: domenę strony, podany adres e-mail (przy aktywacji konta) oraz dane diagnostyczne opisane wyżej (statusy usług, wersje, liczby zaległych aktualizacji, historię aktualizacji, nazwy aktywnych wtyczek, stan automatycznych aktualizacji i spis rdzenia, wtyczek oraz motywów z wersjami). Nazwy aktywnych wtyczek są potrzebne po to, żeby panel mógł napisać, która wtyczka została wyłączona, zamiast ogólnego „coś się zmieniło". Spis z wersjami służy do wykrywania znanych podatności. Jedzie tylko w dobowej sekcji bezpieczeństwa, a panel przyjmuje go wyłącznie z podpisanej odpowiedzi i nie pokazuje go na stronie statusu. Loginów administratorów nie wysyłamy: panel dostaje ich liczbę i jednokierunkowy odcisk zbioru kont, po którym widać zmianę składu, ale nie da się odczytać, kto to jest. Moduły ochrony są domyślnie WYŁĄCZONE i nic nie zbierają, dopóki ich nie włączysz. Włączony moduł zapisuje w bazie strony treść błędów JavaScript, plik, w którym padły, i spis skryptów na pilnowanych stronach; panel dostaje ich zestawienie oraz liczby dodań do koszyka, zamówień, wysłanych formularzy i nowych komentarzy (bez ich treści i autorów). Nie zbieramy wartości pól, treści formularzy, ciasteczek ani adresów z parametrami, a komunikat serwera poczty trafia do panelu bez adresów e-mail. Wyłączenie modułu zdejmuje skrypt ze strony i kasuje zebrane zgłoszenia. Żadnych treści, użytkowników ani haseł. Sekretny endpoint wymaga klucza; bez niego odpowiada 403.

= Multisite =
Sieć multisite jest obsługiwana: każda podstrona łączy się z panelem osobno (własny sekret, własny adres, własna strona w panelu), a liczba kont z pełnymi uprawnieniami obejmuje też super-adminów sieci, bo mają dostęp do wszystkich podstron. Historia aktualizacji jest wspólna dla sieci, tak jak wspólne są wtyczki i motywy. Zalecamy aktywację sieciową: przy aktywacji tylko na wybranej podstronie historia zapisze wyłącznie te aktualizacje, które akurat poszły w jej kontekście. Rozmiar instalacji na multisite dotyczy całej sieci i tak jest opisany.

= Ograniczenia =
* Test SMTP sprawdza połączenie z serwerem poczty, nie faktyczne doręczenie.
* Miejsce na dysku: hosting współdzielony nie ujawnia limitu konta, więc podajesz go w ustawieniach wtyczki.

== Installation ==

1. Wgraj i aktywuj wtyczkę.
2. Wejdź w Calmfox Watch w menu kokpitu (pozycja z ikoną, zaraz pod „Kokpitem").
3. Aktywuj pakiet Free (nowe konto) albo wklej token instalacji z ekranu Integracje w panelu.

== Changelog ==

= 1.14.0 =
* Przynęty (do włączenia w karcie „Moduły ochrony”, pakiety płatne): ukryty odnośnik w stopce, wpis w robots.txt, fałszywy formularz logowania i fałszywy adres API. Odwiedzający ich nie widzi. Wysłanie formularza albo wywołanie adresu API otwiera zdarzenie w panelu, samo wejście na adres zostaje w dzienniku na ekranie wtyczki.
* Do panelu trafia sieć źródłowa (IPv4 /24, IPv6 /48), nie pełny adres. Pełny adres zostaje w dzienniku tej strony, najwyżej 50 wpisów z ostatnich 30 dni. Treść wpisana w fałszywy formularz nie jest zapisywana.

= 1.13.1 =
* Moduł „Komentarze” rozpoznaje komentarze nieużywane: gdy od co najmniej trzech dni (najwyżej tygodnia) nie dodano żadnego komentarza poza spamem, panel i ekran wtyczki zalecają wyłączenie komentarzy w WordPressie (Ustawienia → Dyskusja). Otwarte komentarze bez czytelników są wyłącznie kanałem spamu.

= 1.13.0 =
* Moduł „Komentarze”: liczniki nowych komentarzy z podziałem na opublikowane, oczekujące na moderację i oznaczone jako spam. Przyrost co najmniej pięciokrotnie powyżej zwykłego poziomu z ostatniego tygodnia (od 30 komentarzy na dobę) albo ponad 200 komentarzy na dobę bez historii porównawczej otwiera zdarzenie w panelu. Opis zdarzenia podaje podział na spam, moderację i komentarze opublikowane.
* Moduł jest dostępny tam, gdzie nowe wpisy przyjmują komentarze albo gdzie są już jakiekolwiek komentarze. Nie wstawia skryptu na front: liczy serwer w chwili zapisu. Notatki redakcji i zamówień WooCommerce nie są liczone.
* Karta modułów nazywa się teraz „Moduły ochrony”.

= 1.12.1 =
* Panel może poprosić o świeży odczyt sekcji bezpieczeństwa (przycisk „Sprawdź podatności teraz” przy karcie „Znane podatności”): wtyczka przelicza wtedy sekcję z pominięciem dziesięciominutowej pamięci podręcznej, najwyżej raz na minutę. Dzięki temu panel widzi nowe wersje zaraz po aktualizacji, a nie po kwadransie.

= 1.12.0 =
* Sekcja bezpieczeństwa wysyła spis rdzenia, wtyczek i motywów z wersjami, także wyłączonych. Panel porównuje go z bazą znanych podatności i mówi, do której wersji zaktualizować. Spis jedzie wyłącznie do panelu, tylko z podpisanej odpowiedzi.

= 1.11.0 =
* Ochrona koszyka i ochrona formularzy: dwa moduły do włączenia na ekranie wtyczki. Skrypt dodany do koszyka, który go wysypuje, był dotąd niewidoczny dla monitoringu: strona odpowiadała, a klient nie mógł nic kupić. Po włączeniu modułu przeglądarki odwiedzających zgłaszają wtyczce błędy JavaScript, skrypty, które się nie wczytały, i nieudane żądania koszyka, zamówienia oraz formularzy. W panelu widać, na jakiej stronie padło, jaki błąd, w którym pliku i czy na tej stronie pojawił się niedawno nowy skrypt.
* Liczniki po stronie serwera: dodania do koszyka, zamówienia i nieudane płatności w WooCommerce oraz wysłane formularze (Contact Form 7, Gravity Forms, WPForms, Elementor Pro, Fluent Forms, Formidable) i nieudane wysyłki poczty. Brak dodań do koszyka o porze, w której zwykle jest ich kilka, jest sygnałem nawet wtedy, gdy przeglądarka nie zdążyła niczego zgłosić.
* Włączony moduł staje się w panelu osobnym obserwowanym elementem, z własną historią, dostępnością i zdarzeniami — tak samo jak monitoring strony głównej. Wyłączenie modułu zdejmuje element.
* Moduły są domyślnie wyłączone i wchodzą w pakiety płatne. W pakiecie Free ekran wtyczki mówi to wprost, zamiast pokazywać przełącznik, który nic nie zrobi.
* Karta „Ochrona koszyka i formularzy" na ekranie wtyczki: przełączniki modułów, liczby z ostatniej doby, ostatnie błędy i nowe skrypty na pilnowanych stronach.

= 1.10.0 =
* Zakładanie konta Free z wtyczki pyta o akceptację regulaminu i dokumentów prawnych, gdy panel je opublikuje: w formularzu pojawiają się tytuły z wersją, treść każdego dokumentu do rozwinięcia i jedno pole „Akceptuję powyższe dokumenty". Bez zaznaczenia konto nie powstaje, a zgoda zapisuje się w panelu razem z kontem. Dopóki żaden dokument nie obowiązuje, formularz wygląda jak dotąd.
* Dokumenty są zawsze pobierane świeżo z panelu, wtyczka ich nie przechowuje. Gdy lista zmieni się w trakcie wypełniania formularza, ekran wraca z aktualną listą, żeby zgoda dotyczyła treści, którą naprawdę widać.
* Kłopot z pobraniem dokumentów nie zatrzymuje aktywacji: konto powstaje, a o akceptację zapyta panel przy pierwszym wejściu. Łączenie przez watch.calmfox.net i tokenem działa bez zmian.

= 1.9.4 =
* Kafelek stoi na pełnej szerokości nad kolumnami kokpitu, więc jego trzy kolumny mieszczą się obok siebie przy każdym układzie kokpitu.

= 1.9.3 =
* Kafelek na pulpicie w trzech kolumnach: ocena z obszarami, sprawy do przejrzenia, parametry monitoringu z przyciskami. W wąskiej kolumnie kokpitu kolumny układają się jedna pod drugą.

= 1.9.2 =
* Pierścień kondycji na ekranie wtyczki ma stały, niewielki rozmiar i stoi obok legendy obszarów, a nie nad nią.
* Pierścień na pulpicie i na ekranie wtyczki, zamiast liczby oceny jak dotąd.

= 1.8.1 =
* Parowanie kluczem z panelu działa znowu na stronach zakładanych od sierpnia. Klucz instalacji urósł po stronie huba z 16 do 32 znaków (128 bitów zamiast 64), a wtyczka wpuszczała nadal wyłącznie krótszy: świeżo dodana strona odbijała się od komunikatu „Token z panelu ma zły format", choć klucz z panelu był poprawny. Teraz wtyczka przyjmuje obie długości, dokładnie tak jak przyjmuje je hub, więc strony sprzed zmiany parują się dalej swoim krótszym kluczem.

= 1.8.0 =
* Kafelek na pulpicie pokazuje teraz PARAMETRY monitoringu, czyli to, co na tej stronie w ogóle pilnujemy, każdy z własnym stanem. Bez tej listy „nic nie wymaga uwagi" nie mówiło, czego właściwie nic nie wymaga.
* Strona w pakiecie Free dostaje na pulpicie i na ekranie wtyczki uczciwe zaproszenie wyżej: co Free obejmuje, czego nie, i przycisk prowadzący prosto do wyboru pakietu dla TEJ strony.
* Przycisk „Zobacz pakiety" prowadził dotąd do ekranu ustawień (progi i okna serwisowe), bo pakiety mieszkały tam, zanim panel dostał własny ekran pakietu. Teraz otwiera właściwe miejsce.

= 1.7.0 =
* Calmfox Watch ma własną pozycję w menu kokpitu, z ikoną, zaraz pod „Kokpitem". Dotąd ekran wisiał w Ustawieniach, czyli zaglądał do niego wyłącznie ten, kto go szukał. Stary adres (Ustawienia → Calmfox Watch) przekierowuje na nowy razem z parametrami, więc zakładki i linki z maili działają dalej.
* Pulpit kokpitu dostaje kafelek z kondycją strony: status, liczby sprawdzeń i najwyżej trzy najpilniejsze sprawy (awarie przed ostrzeżeniami), z odnośnikiem do pełnego ekranu. Chodzi o osobę, która weszła do kokpitu po czymś innym i właśnie mija awarię.

= 1.6.0 =
* Sprawdzenie, które zapala się na czerwono, mówi teraz także, CO ma być zamiast tego: docelowe uprawnienia pliku, wartość ustawienia, adres w konfiguracji. Dotąd kończyło się na opisie problemu, więc „uprawnienia 666" trzeba było samemu przetłumaczyć na „ustaw 640 plikowi wp-config.php".
* Tam, gdzie naprawa mieści się w jednym poleceniu, wtyczka pokazuje je gotowe do skopiowania (chmod z konkretną ścieżką, wp config set, composer install --no-dev). Kto nie ma dostępu do serwera, przekazuje tę linijkę hostingodawcy zamiast opisywać sprawę własnymi słowami. Polecenia niczego nie uruchamiają same — to przykład dla człowieka, a jednym kliknięciem wtyczka naprawia dalej tylko to, co potrafi cofnąć.
* Podpowiedzi widać w kokpicie i w panelu Calmfox Watch, bo do wtyczki zagląda zwykle kto inny niż do panelu.

= 1.5.1 =
* Panel Calmfox Watch przeprowadził się na watch.calmfox.net. Wtyczka bierze nowy adres sama, także na stronach sparowanych wcześniej — adres zapisany przy parowaniu przestawia się przy pierwszym wczytaniu ustawień. Stary adres nadal działa (przekierowanie zachowujące metodę żądania), więc strona, która nie zaktualizuje wtyczki, monitoringu nie traci. Adres wpisany ręcznie, np. do środowiska testowego, zostaje nietknięty.

= 1.5.0 =
* Wyłączenie automatycznych aktualizacji przestaje być niewidoczne. Dotąd sprawdzaliśmy wyłącznie stałą WP_AUTO_UPDATE_CORE, więc wtyczka blokująca aktualizacje (robi to filtrem) i wyłączenie auto-aktualizacji per wtyczka w kokpicie przechodziły bez śladu. Teraz czytamy wszystkie trzy źródła: stałą, filtr wyłączający i opcje auto_update_plugins / auto_update_themes.
* Zmiana zestawu aktywnych wtyczek trafia do panelu. Do sekcji zdrowia dochodzi lista aktywnych wtyczek i odcisk jej składu, więc panel otwiera zdarzenie, gdy wtyczka zostanie wyłączona albo dojdzie nowa. Deaktywacja wtyczki zabezpieczającej to klasyczny pierwszy krok po przejęciu kokpitu.
* Zdarzenie, które okazało się zaplanowaną zmianą, zamkniesz w panelu jednym kliknięciem. Nie pomniejsza wtedy dostępności ani czasów reakcji, ale zostaje widoczne w historii i w raporcie.

= 1.4.0 =
* Podpisywanie odpowiedzi: przy każdym odpytaniu panel wysyła jednorazowy znacznik, a wtyczka podpisuje nim odpowiedź kluczem instalacji (HMAC-SHA256 w nagłówku). Dzięki temu widać, czy wynik powstał naprawdę teraz na tej stronie, czy ktoś podstawił pod ten adres statyczny plik albo powtarza starą kopię. Odpowiedź bez ważnego podpisu nie nadpisuje stanu strony i otwiera zdarzenie w panelu.

= 1.3.0 =
* Obsługa multisite: super-adminowie sieci wliczani do kont z pełnymi uprawnieniami (mają dostęp do wszystkich podstron), historia aktualizacji wspólna dla sieci, rozmiar instalacji opisany jako sieciowy.
* Wyłączenie wtyczki nie jest już ciche: panel otwiera zdarzenie i powiadamia. Wyciszenie monitoringu bywa pierwszym krokiem po przejęciu kokpitu, więc klient ma o tym wiedzieć.

= 1.2.0 =
* Miejsce na dysku bez bajek: na hostingu współdzielonym PHP raportuje cały wolumen serwera (widzieliśmy „wolne 4,8 TB” na koncie z kilkoma GB limitu), więc takiej liczby już nie pokazujemy — mierzymy rozmiar instalacji, a limit konta możesz podać w ustawieniach wtyczki i wtedy pilnujemy zajętości.
* Napraw jednym kliknięciem: uprawnienia wp-config.php i katalogów zapisywalnych dla wszystkich, wyłączenie XML-RPC i edytora plików w kokpicie. Każda naprawa opisana przed kliknięciem, wyłączenia odwracalne.
* Pakiet strony w kokpicie: co dokłada wyższy próg i link prosto do zakupu w panelu — w kontekście tej konkretnej strony.
* Linki do panelu prowadzą teraz do właściwej strony (panel sam przełącza kontekst).

= 1.1.2 =
* „Sprawdź ponownie" w kokpicie (i `wp plugin update`) omija cache manifestu — świeże wydanie widać od razu, bez czekania na wygaśnięcie 12-godzinnego cache'u.

= 1.1.1 =
* Identyfikacja wizualna Calmfox Watch: logo na ekranie ustawień (wariant na jasny i ciemny kokpit), znak marki w kartach aktualizacji i oknie „Więcej informacji", skrót do panelu i stan połączenia w wierszu wtyczki na liście.

= 1.1.0 =
* Połącz przez watch.calmfox.net: jeden przycisk zamiast ręcznego tokenu — logujesz się (albo rejestrujesz) w panelu, wybierasz organizację i wracasz do kokpitu ze sparowaną wtyczką. Strona nie musi wcześniej istnieć w panelu.
* Ręczne wklejanie tokenu zostaje jako opcja awaryjna.

= 1.0.0 =
* Start: endpoint zdrowia, higiena bezpieczeństwa, historia aktualizacji, aktywacja Free i parowanie tokenem.
