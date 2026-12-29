# PH Seismic Watch — PHIVOLCS-connected dashboard

This project is an independent dashboard that reads the publicly published DOST-PHIVOLCS latest earthquake bulletin page:

- https://earthquake.phivolcs.dost.gov.ph/

It does **not** use USGS as its earthquake data source.

## Files

- `index.html` — responsive dashboard, interactive map, filters, statistics, records table, bulletin detail modal.
- `api.php` — server-side PHIVOLCS bulletin reader and JSON adapter.

## Requirements

- PHP 8.0+ recommended
- PHP extensions: `curl` and `dom`
- Internet access from the PHP server
- A modern browser
- Leaflet and OpenStreetMap tiles are loaded from their public CDNs

## Run locally

1. Put `index.html` and `api.php` in the same folder.
2. Open a terminal in that folder.
3. Start PHP's built-in development server:

   ```bash
   php -S 127.0.0.1:8000
   ```

4. Open this URL in your browser:

   `http://127.0.0.1:8000/index.html`

Do not open `index.html` using a `file://` URL. The PHP backend must run for the live PHIVOLCS connection.

## Deploy

Upload both files to the same directory on a PHP-enabled web host with outbound HTTPS access. Open `index.html` through that host.

## How it works

1. The browser requests `api.php?action=latest`.
2. PHP fetches the official PHIVOLCS latest-earthquake page over HTTPS.
3. PHP parses the published table into JSON event records.
4. The browser plots the coordinates and displays the published magnitude, depth, time, and location.
5. When an event is selected, the browser asks `api.php?action=detail` for the matching official PHIVOLCS bulletin details.

The backend only fetches HTTPS pages on `earthquake.phivolcs.dost.gov.ph` and validates bulletin paths before retrieving event details.

## Important limitations

- PHIVOLCS publishes its bulletins as web pages; this project adapts that public page and is **not** an official PHIVOLCS API.
- The dashboard can only show events present on the current PHIVOLCS latest-events page. For complete historical research, use the official PHIVOLCS earthquake catalogue or monthly archives.
- Reported and instrumental intensities are shown when they are present in the text extracted from the selected bulletin. If PHIVOLCS presents some information as an image or it is absent, open the original bulletin.
- The map is a visualization aid, not a hazard map and not a prediction tool.
- This dashboard does not issue earthquake or tsunami warnings. Always follow official DOST-PHIVOLCS and local government advisories.

## Official references

- Latest earthquake information: https://earthquake.phivolcs.dost.gov.ph/
- DOST-PHIVOLCS: https://www.phivolcs.dost.gov.ph/
- PHIVOLCS Tsunami Information: https://tsunami.phivolcs.dost.gov.ph/
