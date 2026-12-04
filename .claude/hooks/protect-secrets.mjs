// PreToolUse guard for AGENTS.md "Secret handling". Exit code 2 blocks the
// tool call and shows the reason to Claude. A guardrail against mistakes, not a
// security boundary. Kept in step with classifence-api's hook of the same name.
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const deny = (reason) => {
  process.stderr.write(`Blocked by .claude/hooks/protect-secrets.mjs: ${reason}. See AGENTS.md "Secret handling".\n`);
  process.exit(2);
};

// Mirrors the exclusions in .gitignore and .ignore.
export function isSecretPath(p) {
  if (!p) return false;
  const parts = String(p).split(/[\\/]+/).filter(Boolean);
  const base = (parts.at(-1) || '').toLowerCase();
  if (/^\.env(\..+)?$/.test(base) && base !== '.env.example') return true;
  if (parts.some((s) => /^\.?secrets$/i.test(s))) return true;
  if (/\.(pem|key|p12|pfx|secret)$/.test(base)) return true;
  return base === 'auth.json' || /credentials.*\.json$/.test(base);
}

// Glob patterns ("**/.env*", ".secrets/**") that would match secret files.
export function isSecretGlob(g) {
  if (!g) return false;
  return /(^|[\\/{,])\.env(?!\.example\b)/i.test(g) || /(^|[\\/{,])\.?secrets([\\/}*,]|$)/i.test(g) || isSecretPath(g);
}

const SECRET_MENTION = [
  /(^|[\s'"=:\\/(,;|&<>`])\.env(?!\.example\b)(\.[\w.*-]+)?(?=$|[\s'"\\/),;|&<>`*])/i,
  /(^|[^\w.-])\.secrets(?![\w-])/i,
  /(^|[^\w.-])secrets[\\/]/i,
  /(^|[\s'"\\/])auth\.json\b/i,
];

const ENV_DUMP = [
  /(^|[;&|(]\s*)(printenv|set)\s*($|[;&|>)])/,
  /(^|[;&|(]\s*)env\s*($|[;&|>)])/,
  /\b(Get-ChildItem|gci|ls|dir|Get-Item)\s+env:\s*\*?\s*($|[;|)])/i,
  /\[(System\.)?Environment\]::GetEnvironmentVariables\s*\(/i,
  /\/proc\/[\w]+\/environ/,
];

// Recursive reads that ignore .ignore and could open .env or .secrets/.
const UNSCOPED_SEARCH = [
  [/(^|[\s;&|(])grep\s+(-[\w]*[rR][\w]*|--recursive)\b/, 'recursive grep reads .env; use the Grep tool, which honours .ignore'],
  [/(^|[\s;&|(])rg\b[^;&|]*\s(--no-ignore\b|-u+\b)/, 'rg --no-ignore/-u bypasses .ignore'],
  [/(^|[\s;&|(])findstr\b[^;&|]*\s\/s\b/i, 'findstr /s reads .env; use the Grep tool'],
  [/-Recurse\b[\s\S]*\b(Select-String|Get-Content|gc|cat|type)\b/i, 'recursive PowerShell reads include .env; use the Grep tool'],
  [/(^|[\s;&|(])find\b[^;&|]*-exec\s+(cat|grep|head|tail|less|more|strings|xxd|od|type)\b/, 'find -exec reads .env; use the Grep tool'],
];

export function checkCommand(cmd) {
  if (SECRET_MENTION.some((re) => re.test(cmd))) return 'the command mentions .env, .secrets/, auth.json or a credential file';
  if (ENV_DUMP.some((re) => re.test(cmd))) return 'dumping the process environment is not allowed';
  for (const [re, why] of UNSCOPED_SEARCH) if (re.test(cmd)) return why;
  return '';
}

function main() {
  let input;
  try {
    input = JSON.parse(readFileSync(0, 'utf8'));
  } catch {
    return; // Not a hook payload; nothing to check.
  }
  const t = input.tool_input || {};
  switch (input.tool_name) {
    case 'Read':
    case 'Edit':
    case 'Write':
    case 'MultiEdit':
    case 'NotebookEdit':
      if (isSecretPath(t.file_path || t.notebook_path)) deny(`${input.tool_name} of a secret or environment file`);
      break;
    case 'Grep':
      if (isSecretPath(t.path) || isSecretGlob(t.glob)) deny('searching secret or environment files');
      break;
    case 'Glob':
      if (isSecretPath(t.path) || isSecretGlob(t.pattern)) deny('listing secret or environment files');
      break;
    case 'Bash':
    case 'PowerShell': {
      const why = checkCommand(String(t.command || ''));
      if (why) deny(why);
      break;
    }
  }
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) main();
