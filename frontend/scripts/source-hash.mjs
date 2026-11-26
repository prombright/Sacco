// A fingerprint of everything the built app is made from (frontend source, public files, build
// settings), written into the live build as dist-live/source-hash.txt. The deploy script works out
// the same fingerprint on the server and refuses to publish a build older than the code.
// Keep the file list and the method the same as in tools/deploy-staffsacco.sh.
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { existsSync } from 'node:fs'
import { join } from 'node:path'

const root = execFileSync('git', ['rev-parse', '--show-toplevel'], { encoding: 'utf8' }).trim()
export const SOURCES = [
  'frontend/src', 'frontend/public', 'frontend/index.html', 'frontend/package.json', 'frontend/package-lock.json',
  'frontend/vite.config.ts', 'frontend/tailwind.config.js', 'frontend/postcss.config.js', 'frontend/tsconfig.json',
]
const listed = execFileSync('git', ['ls-files', '--cached', '--others', '--exclude-standard', '--', ...SOURCES], { cwd: root, encoding: 'utf8' })
const paths = [...new Set(listed.split('\n').filter(Boolean))].filter((p) => existsSync(join(root, p))).sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))
// git's own blob ids, so line endings (Windows here, Linux on the server) don't change the result
const ids = execFileSync('git', ['hash-object', '--stdin-paths'], { cwd: root, input: paths.join('\n') + '\n', encoding: 'utf8' }).trim().split('\n')
const text = paths.map((p, i) => `${ids[i]} ${p}`).join('\n') + '\n'
process.stdout.write(createHash('sha256').update(text).digest('hex') + '\n')
