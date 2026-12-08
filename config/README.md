# config/ - your settings live here

This folder belongs to **you**. Stackwart puts nothing of yours into the
Docker image or into a hidden volume: your configuration is in this visible
folder, next to the project, and survives restarts, rebuilds and updates.

In the Docker setup (`docker-compose.example.yml`) this folder is mounted into the
container as `/config` (`./config:/config`).

| File | What it is | Created |
|---|---|---|
| `config.yaml` | The **starting values**: default update policy, check intervals, backup volume, Ollama address and models, notification channels. Comments allowed. | on first start, from `docker/config.default.yaml` - if it does not exist yet |
| `secrets.env` | **Secrets** such as the n8n API key, one `NAME=value` per line. Never committed, read on every request (no restart needed). | on first start, from `secrets.env.example` - if it does not exist yet |

Both files are listed in `.gitignore`; only this README and `.gitkeep` are part of the repository.

## config.yaml and the dashboard

Almost everything in `config.yaml` can also be set in the dashboard
(*Expertenansicht -> Einstellungen*). **The dashboard wins:** what you save there
overrides `config.yaml`, which is only the starting value for everything you have
not changed in the dashboard. "Auf config.yaml zurücksetzen" per section makes the
file's values count again. The dashboard never rewrites `config.yaml`. You never
*have* to edit it by hand.

## secrets.env

```
N8N_API_KEY=your-key
```

The n8n API key can be entered in the dashboard (*Einstellungen -> Aktivität*); it is
written into this file and never shown again. An environment variable of the same name
on the container takes precedence over the file. Keep the file private (the dashboard
writes it with mode 0600 where the filesystem allows it).

## Backing up

Copy the two files (`config.yaml`, `secrets.env`) somewhere safe - that is all of
your configuration. The dashboard's own settings (SQLite) and the job state are in
the Docker volume `stackwart-data`, the container backups in `stackwart-backups`.
Treat `secrets.env` like a password: do not put it in a public place.

## Without Docker (development, `php -S`)

Outside a container the tool looks for `config/config.yaml` and `config/secrets.env`
in the project folder. If only an old `config.yaml` / `secrets.env` in the project
root exists, that one is still used; the `config/` folder wins when both exist.
`CONFIG_PATH` and `SECRETS_FILE` override both.
