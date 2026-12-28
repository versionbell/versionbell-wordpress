# Changes

## 0.4.0

- A button "Connect" on the settings page: sign in to VersionBell, press Allow, and the site has its key and sends the first list. Nobody copies a key any more; a key typed by hand still works, under "I have a key".
- The settings page shows the name of the system that the site is connected as.

## 0.3.1

- When the service refuses the API key, the settings page says why in the service's own words: for example, a key that belongs to another site.
- A theme with a folder whose name begins with "page-" is marked: only a site whose theme has one can be attacked through CVE-2026-87902, so an outdated WordPress there comes first. The folder's name is not sent.

## 0.3.0

- First public version.
