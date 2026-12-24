# Changelog

Formato [Keep a Changelog](https://keepachangelog.com/it/1.1.0/), versionamento
[semantico](https://semver.org/lang/it/).

## [1.2.0] — 2026-12-23

### Aggiunto

- **Modulo `sicurezza`, attivo di base**: ogni sito Cartesio si protegge da
  solo, senza plugin e senza servizi esterni.
  - *Scudo*: esamina ogni richiesta prima di WordPress e ferma sonde,
    caricamento di PHP, lettura di file del server, elenco degli utenti,
    XML-RPC, tentativi sul database; dopo 5 password sbagliate l'indirizzo non
    prova più per un'ora, dopo 4 sonde è fermo 24 ore. Dati nel database.
  - *Blindatura*: impostazioni di WordPress più strette e intestazioni di
    sicurezza; a comando, PHP non eseguibile tra i file caricati.
  - *Sentinella*: controllo quotidiano di amministratori, codice e file
    caricati, con semaforo; l'impronta del codice si prende da sola a ogni
    deploy (`wp cartesio migrate`).
  - *Rapporto*: Strumenti › Sicurezza, `wp cartesio sicurezza …`, REST con
    chiave `CARTESIO_SICUREZZA_TOKEN`.

### Da sapere prima di aggiornare un sito

- XML-RPC viene chiuso: se il sito lo usa (app di WordPress, Jetpack),
  `CARTESIO_SICUREZZA_XMLRPC=1` nel `.env`.
- Sito dietro un proxy (Cloudflare è già riconosciuto): dichiararlo con
  `CARTESIO_SICUREZZA_PROXY`, altrimenti lo scudo ferma le richieste di attacco
  ma non ferma mai un indirizzo.
- Per partire con prudenza su un negozio: `CARTESIO_SICUREZZA_MODO=osserva`
  per qualche giorno, poi si guarda il registro e si toglie.
- Le regole sono quelle già in uso sui siti seguiti dal centro (Kraken 1.1).

## [1.1.1] — 2026-12-02

### Corretto

- **`analytics`: Global Privacy Control e Do Not Track valgono anche per gli
  eventi registrati dal server** (moduli, carrello, acquisto). Prima li
  rispettava solo lo script nel browser, mentre l'informativa dice «non
  misuriamo nulla». Ora `cartesio_analytics_record()` scarta ogni evento di una
  richiesta con `Sec-GPC: 1` o `DNT: 1`.
- **`analytics`: percorso giusto per i moduli inviati ad `admin-post.php`.**
  Finivano come `/wp/wp-admin/admin-post.php`; ora prendono la pagina di
  provenienza, come le chiamate AJAX e REST.

Segnalati dalla prova su C.A.R.E.

## [1.1.0] — 2026-12-02

### Aggiunto

- **Modulo `analytics`: statistiche del sito senza servizi esterni**, attivo di
  base. Conta visitatori, pagine viste, provenienza (motori di ricerca, social,
  assistenti AI, email, link, campagne UTM, Google Ads) e azioni: clic su
  telefono, email, WhatsApp e mappa, moduli inviati (CF7, Gravity Forms e
  WPForms dal server), download, link verso altri siti, ricerche nel sito,
  pagine non trovate, e per WooCommerce prodotto visto, carrello, cassa e
  acquisto (contato una volta sola, dal server). Niente cookie, nessun IP
  salvato: codice anonimo del visitatore con un sale che cambia ogni giorno.
  Rispetta Global Privacy Control e Do Not Track; non conta robot e chi lavora
  sul sito.
- Pagina **Statistiche** nel pannello, riquadro nella bacheca, endpoint
  `GET /wp-json/cartesio/v1/statistiche` (chiave `CARTESIO_ANALYTICS_TOKEN`),
  comandi `wp cartesio statistiche` e `wp cartesio statistiche-manutenzione`.
- Testo suggerito per l'informativa in Impostazioni › Privacy.

### Da fare sui progetti

- Dopo `composer update cartesio/toolkit`: aggiungere all'informativa il
  paragrafo «Statistiche del sito» (Impostazioni › Privacy › guida).
- Per i report Cartesio: `CARTESIO_ANALYTICS_TOKEN` nel `.env` di produzione
  (almeno 24 caratteri casuali).
- Per non usarlo: togliere `analytics` da `CARTESIO_TOOLKIT_MODULES`.

## [1.0.1] — 2026-08-13

### Corretto

- **`drift` non segnala più gli stili globali vuoti.** Il confronto era fatto
  sulla stringa JSON esatta: bastava uno spazio in più — e WordPress li scrive
  con gli spazi — perché un record mai toccato risultasse drift. Ora il JSON
  viene decodificato e contano solo `styles` e `settings` non vuoti.

## [1.0.0] — 2026-08-12

Prima release. Estratto dai mu-plugin dello starter per poter essere aggiornato
in un posto solo su tutti i progetti.

### Aggiunto

- **Migrazioni versionate del database.** Comandi `wp cartesio migrate`,
  `migrate-status`, `migrate-mark`. Tracking in `cartesio_migrations_applied`,
  esecuzione in ordine di nome file, stop al primo errore.
- **Rilevamento del drift.** `wp cartesio drift` elenca template, parti di template
  e stili globali finiti nel database invece che nei file. `--reset` li elimina,
  `--porcelain` restituisce exit 1 per l'uso in CI e nel deploy. I menu
  (`wp_navigation`) sono contenuto e non contano come drift, salvo
  `--include-menus`.
- **Guardrail sugli ambienti.** Fuori dalla produzione: email bloccate salvo
  allowlist, webhook WooCommerce fermi, gateway forzati in sandbox o ridotti ai
  metodi offline, badge dell'ambiente nella admin bar.
- **Separazione contenuti/struttura.** Site Editor chiuso a chi non è nel team e
  a tutti in produzione, "Modifica template" rimosso dall'editor, pattern remoti
  disattivati.
- **Profili di editing per progetto.** `CARTESIO_EDITING` sceglie fra
  `contenuti`, `composizione` e `struttura`: quanta libertà dare al cliente è
  una decisione del singolo sito, non una regola del modello. Il default è il
  profilo più chiuso, e `struttura` è ignorato sui temi classici, dove il Site
  Editor non esiste.
- **Moduli disattivabili** con `CARTESIO_TOOLKIT_MODULES`.
