# Com-chain API

This API allows Biletujo (Com-Chain multi-currency wallet) and tha admin pages
to communicate with the Com-Chain node back-end. 

It was created and is maintained by Florian and Dominique (see com-chain.org)

## Features 
The files in this api have the following purpose:

Check the node is up:

├── ping.php

├── dbcheck.php

Authentication and authorization:

├── auth.php

├── checkAdmin.php

Access the Blockchain Node:

├── api.php

Access the DB node:

├── enroll.php       - used by the administration

├── getadd.php       - used by the administration

├── getuid.php       - used by the administration

├── trnslist.php     - to retrieve an index-based set of transactions

├── export.php       - to retrieve a time-based set of transaction 

├── keys.php         - store and retrieve message keys 

Access to the IPFS node:

├── ipfsadd.php

├── ipfscat.php


Scripts:

├── parser.py         - for filling the DB from Blckchain Logs

├── update.sh         - for filling the DB from Blckchain Logs

├── webhook.py        - for sending whebhook (called from parser.py and ReSendFailedWebhook.py

├── ReSendFailedWebhook.py


Others files are helpers or library

## Our Philosophy

- Empower the people: Give people the ability to interact with the Ethereum blockchain easily, without having to run a full node.

- Make it easy & free: Everyone should be able to create a wallet and send Tokens without additional cost.
People are the Priority: People are the most important.

- If it can be hacked, it will be hacked: Never save, store, or transmit secret info, like passwords or keys. Open source & auditable.

## Native ETH submissions

The API refuses transactions carrying native ETH, including contract creation
with value, unless it can recover the signer and the signer is an authorized
ETH funding administrator. The check reads `/etc/comchain-api/eth-senders.list`
on each positive-value submission without making network requests. A missing
or unreadable file is logged and all positive-value submissions are refused.
Zero-value submissions do not read this file. The restriction applies only to
the PHP API. The existing legacy signer recovery does not recover
chain-ID-protected signatures.

Install the file outside the web root, readable but not writable by PHP. Run
these commands as root from the repository root:

```sh
install -d -o root -g www-data -m 0750 /etc/comchain-api
install -o root -g www-data -m 0640 eth-senders.list.example /etc/comchain-api/eth-senders.list
```

The example lists no address: add the funding addresses to the installed
file before deploying, or every positive-value submission is refused.

Use one `0x`-prefixed, 40-hex-digit address per line. Matching is
case-insensitive. Blank lines, surrounding whitespace, and comments starting
with `#` are ignored, including trailing comments. Invalid entries are skipped
and logged by line number and reason without logging the entry itself. Edit the
file to add or remove a sender; no restart is needed.

## Test

Run tests in Docker (no local PHP needed):
- `./bin/test` — defaults to PHP 8.3
- `./bin/test -V 7.4` — choose a PHP version (matrix: >= 7, ie:
  `7.0.33`, `7.4`, `8`)
- `./bin/test -V 7.4,8.3` — run multiple versions in one call (comma-separated)
- `./bin/test -V all` — run every known `php:<N.M>-cli-alpine` tag (discovered
  from Docker Hub and cached in `.docker-cache/php-cli-tag-cache.txt`; cache
  refreshes weekly)

Coverage (HTML in `./.coverage-html`):
- `./bin/test --coverage`
- `./bin/test -V 7.0 --coverage` (works across the matrix)
- After a coverage run, open `.coverage-html/index.html` (a clickable
  link is printed)

Notes
- The runner builds a versioned image and caches by tag
  (`comchain-phpunit:<version>`).
- No repo phpunit.xml required; the script generates one per run.
- Officially exercised versions: 7.0.33, 7.4.33, 8.3.29.

## Contact

If you can think of any other features or run into bugs, let us know. You can drop a line at it {at} monnaie {-} leman dot org.
