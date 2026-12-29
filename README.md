# Naulo courier

Looks up fares for Naulo, a private flight site for family and friends, and delivers them. It stores nothing.

- `Collect`: the site starts it every hour. It takes that hour's questions, asks one at a time with a pause in between, and delivers all answers together, so the site can sleep meanwhile. Aviasales runs beside the others in a job of its own; `gh workflow run collect.yml -f only=aviasales -f minutes=15` starts just that one.
- Photos, a job of `Collect`: downloads the city pictures the site misses from Wikimedia Commons, one at a time. It stops when asked to slow down.
- `Now`: the site starts it when someone waits for an answer.

A source that refuses is left alone, longer each time in a row. Bot checks are never worked around.

Secrets: `NAULO_URL`, `COLLECTOR_SECRET` (the same as on the site), optional `AVIASALES_TOKEN` and `IGNAV_KEY`. Tests: `php tests/run.php`.
