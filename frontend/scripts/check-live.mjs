// Is the committed live build (dist-live) up to date with the code? Run before committing.
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
const now = execFileSync('node', ['scripts/source-hash.mjs'], { encoding: 'utf8' }).trim()
let built = ''
try { built = readFileSync('dist-live/source-hash.txt', 'utf8').trim() } catch {}
if (now !== built) {
  console.error('The live build is out of date: run `npm run build` (in frontend/) and commit dist-live.')
  process.exit(1)
}
console.log('The live build matches the code.')
