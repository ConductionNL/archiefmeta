---
title: Demonstratie iteratie 1 op YouTube
sidebar_position: 10
---

<div lang="nl">

# Tekst voor YouTube

## Titel

Archiefwaardige opslag in Nextcloud: demonstratie iteratie 1 (D2, D3, D5)

## Beschrijving

Nextcloud als archiefwaardige opslag. Deze demonstratie laat alles zien wat iteratie 1 heeft gebouwd, op Nextcloud 35 met S3 Object Lock.

D3: de tab Archief toont classificatie, bewaartermijn, waardering, informatiecategorie, zorgdragers en identificatie uit de opslaglaag. Met bron en leestijd, en niet te wijzigen.
D5: elk bestand krijgt een vast record-ID. Het blijft gelijk na hernoemen, verplaatsen en een andere opslag. Een resolver buiten Nextcloud leidt naar de huidige plek.
D2: Nextcloud weigert een verwijdering tijdens de bewaartermijn. Na een geregistreerd vernietigingsbesluit verdwijnt het bestand, met elke versie in de opslag. Alles komt in het logboek, met het record-ID.

Alles wat u ziet is echt uitgevoerd. De gegevens zijn verzonnen.

Documentatie: https://archiefmeta.conduction.nl
Broncode (AGPL-3.0): https://github.com/ConductionNL/archiefmeta

Een opdracht van het programma Common Ground van VNG, uitgevoerd door Conduction.

## Hoofdstukken

0:00 Inleiding
0:07 D3 Metagegevens uit de opslaglaag
0:42 D5 Een vaste identificatie
1:27 D5 De resolver buiten Nextcloud
1:39 D2 Verwijderen tijdens de bewaartermijn
2:04 D2 Vernietigen na een vernietigingsbesluit
2:37 Geautomatiseerde tests en documenten

</div>
