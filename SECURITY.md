# Security

## What this tool can do

Stackwart talks to the Docker socket. Whoever controls that socket controls the
whole machine. Treat the dashboard like an administrator account:

- keep the port on `127.0.0.1` (the example compose file does) and reach it
  remotely only over a VPN or a reverse proxy that adds HTTPS and its own login;
- set a strong dashboard password on the first visit;
- keep API keys in `secrets.env` or the container environment, never in the web UI;
- back up the `config/` folder next to the compose file (it holds your configuration and keys).

"Stackwart aktualisieren" downloads the newest tagged release of this repository, builds
it and runs it with the same access to the Docker socket. It happens only on your click.
Whoever can publish tags in this repository can therefore get code onto the machine of
everyone who clicks.

## Reporting a vulnerability

Please do **not** open a public issue for a security problem. Use GitHub's
"Report a vulnerability" (private vulnerability reporting) on this repository's
Security tab. Include the version, what you did and what happened. You will get an
answer as soon as possible; a fix is published before details are. If you cannot use GitHub reporting, email **kontakt@tmh-media.info**.

## Scope

In scope: authentication and session handling, request forgery, secrets handling,
anything that lets someone without the password act on containers or read
configuration. Out of scope: attacks that require control of the Docker socket or
the host, and a dashboard that was deliberately exposed to the internet without
protection.
