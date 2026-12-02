// Regenerates the three demo videos from clean demo data: node record-all.mjs
// Needs the Docker stack (api/) and the Vite dev server (front/) running, Chrome and ffmpeg installed.
import { execSync } from 'node:child_process'

const run = (cmd, cwd = import.meta.dirname) => execSync(cmd, { cwd, stdio: 'inherit' })
const fixtures = () => run('docker compose exec -T php bin/console doctrine:fixtures:load --no-interaction', new URL('../api', import.meta.url))

fixtures()
run('node client.mjs')
run('node seed-sales.mjs')
run('node organizer.mjs')
run('node admin.mjs')
fixtures()
