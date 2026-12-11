# Changelog

## 1.2.0

- Opcjonalna akceptacja polityki prywatności przed dodaniem komentarza.
- Link do polityki, własna etykieta (`{policy}`), wersja polityki.
- Zapis akceptacji przy komentarzu (`privacy_accepted`, `privacy_version`,
  `privacy_accepted_at`), widoczny w moderacji i eksporcie CSV.
- Sekcja w README z omówieniem RODO/ePrivacy i źródłami.
- Nadal bez zewnętrznych zależności i bez CDN.

## 1.1.0

- Nowa wbudowana captcha obrazkowa (GD): zniekształcone znaki, szum, linie i łuki.
- Kod captchy jest przechowywany wyłącznie w sesji, token jest podpisany HMAC,
  ważny 15 minut i jednorazowy.
- Limit prób dla jednego wyzwania, odświeżanie captchy przez AJAX.
- Fallback do pytania matematycznego, gdy GD nie jest dostępne.
- Nowe ustawienia: styl wbudowanej captchy, długość kodu, ważność.
- Nadal bez zewnętrznych zależności i bez CDN.

## 1.0.0

- Pierwsze wydanie.
- Struktura zgodna z Modo: jeden plik `modo-comments.php` + katalog `assets/`.
- Komentarze gości i zalogowanych użytkowników.
- Odpowiedzi w wątkach z konfigurowalną głębokością.
- Moderacja: pending / approved / spam / trash.
- Panel moderacji z filtrami, wyszukiwaniem, akcjami zbiorczymi, edycją,
  odpowiedziami i eksportem CSV.
- Widget na dashboardzie i panel komentarzy w edytorze wpisu.
- Captcha: wbudowane pytanie, hCaptcha, reCAPTCHA v2/v3, Cloudflare Turnstile.
- Honeypot, pułapka czasowa, limity zapytań, wykrywanie duplikatów, limit linków,
  lista blokowanych słów.
- Powiadomienia e-mail: administrator, zatwierdzenie, odpowiedź, zgłoszenie.
- Podpisane linki moderacyjne i wypisania z powiadomień.
- Prywatność: tryby IP, retencja, usuwanie po e-mailu, czyszczenie danych.
- Pełne tłumaczenia PL/EN.
- Kompatybilność z podkatalogiem instalacji i trybem multilingual.
