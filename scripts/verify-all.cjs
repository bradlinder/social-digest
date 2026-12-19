const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execFileSync } = require('child_process');
const phpParser = require('php-parser');

const parser = new phpParser.Engine({
  parser: { extractDoc: false, php7: true },
  ast: { withPositions: true }
});

function findFilesByExt(dir, ext) {
  let results = [];
  if (!fs.existsSync(dir)) return results;
  const list = fs.readdirSync(dir);
  for (const item of list) {
    if (item.startsWith('.') || item === 'node_modules' || item === 'vendor') continue;
    const fullPath = path.join(dir, item);
    const stat = fs.statSync(fullPath);
    if (stat.isDirectory()) {
      results = results.concat(findFilesByExt(fullPath, ext));
    } else if (item.endsWith(ext) && !item.endsWith('.bak')) {
      results.push(fullPath);
    }
  }
  return results;
}

/**
 * Replaces PHP <?php ... ?> blocks inside inline <script> tags with valid JS placeholders
 * so Node's vm.Script can syntax-check the surrounding JavaScript without false positives.
 */
function stripPhpForJsCheck(jsSource) {
  let out = '';
  let i = 0;
  let inSingle = false;
  let inDouble = false;
  let inTemplate = false;
  let escaped = false;

  while (i < jsSource.length) {
    if (jsSource.startsWith('<?php', i) || jsSource.startsWith('<?=', i)) {
      const end = jsSource.indexOf('?>', i);
      if (end === -1) break;
      const phpBlock = jsSource.slice(i, end + 2);
      const newlineCount = (phpBlock.match(/\n/g) || []).length;
      const padNewlines = '\n'.repeat(newlineCount);

      if (inSingle || inDouble || inTemplate) {
        out += padNewlines;
      } else {
        out += 'null' + padNewlines;
      }
      i = end + 2;
      escaped = false;
      continue;
    }

    const ch = jsSource[i];
    out += ch;

    if (escaped) {
      escaped = false;
    } else if (ch === '\\' && (inSingle || inDouble || inTemplate)) {
      escaped = true;
    } else if (ch === "'" && !inDouble && !inTemplate) {
      inSingle = !inSingle;
    } else if (ch === '"' && !inSingle && !inTemplate) {
      inDouble = !inDouble;
    } else if (ch === '`' && !inSingle && !inDouble) {
      inTemplate = !inTemplate;
    }
    i++;
  }

  return out;
}

let allPassed = true;

// ==========================================
// 1. PHP AST SYNTAX VERIFICATION
// ==========================================
const phpFiles = [];
if (fs.existsSync('social-digest.php')) {
  phpFiles.push('social-digest.php');
}
phpFiles.push(...findFilesByExt('includes', '.php'));
phpFiles.push(...findFilesByExt('tests', '.php'));

console.log(`\n[1/4] PHP AST Verification (${phpFiles.length} file(s)):`);
for (const file of phpFiles) {
  try {
    const code = fs.readFileSync(file, 'utf8');
    parser.parseCode(code, file);
    console.log(`  [PASS] ${file}`);
  } catch (err) {
    console.error(`  [FAIL] ${file} - Syntax Error: ${err.message} on line ${err.lineNumber}`);
    allPassed = false;
  }
}

// ==========================================
// 2. JAVASCRIPT & INLINE <script> VERIFICATION
// ==========================================
const jsFiles = findFilesByExt('assets', '.js');
console.log(`\n[2/4] JavaScript Syntax Verification (${jsFiles.length} external file(s) + inline PHP scripts):`);
for (const file of jsFiles) {
  try {
    const code = fs.readFileSync(file, 'utf8');
    new vm.Script(code, { filename: file });
    console.log(`  [PASS] ${file}`);
  } catch (err) {
    console.error(`  [FAIL] ${file} - JS Syntax Error: ${err.message}`);
    allPassed = false;
  }
}

const inlineScriptPhpFiles = findFilesByExt('includes', '.php');
for (const file of inlineScriptPhpFiles) {
  const code = fs.readFileSync(file, 'utf8');
  const scriptRe = /<script\b(?![^>]*\bsrc=)[^>]*>([\s\S]*?)<\/script>/gi;
  let match;
  let blockIdx = 0;
  while ((match = scriptRe.exec(code)) !== null) {
    blockIdx++;
    const lineStart = code.slice(0, match.index).split('\n').length;
    const jsBody = stripPhpForJsCheck(match[1]);
    try {
      new vm.Script(jsBody, { filename: `${file}:<script#${blockIdx}@L${lineStart}>` });
      console.log(`  [PASS] ${file} <script>#${blockIdx} (line ${lineStart})`);
    } catch (err) {
      console.error(`  [FAIL] ${file} <script>#${blockIdx} (starts line ${lineStart}) - JS Syntax Error: ${err.message}`);
      allPassed = false;
    }
  }
}

// ==========================================
// 3. VERSION SYNCHRONIZATION CHECK
// ==========================================
console.log(`\n[3/4] Version Synchronization Check:`);
try {
  const mainPhp = fs.readFileSync('social-digest.php', 'utf8');
  const readmeTxt = fs.readFileSync('readme.txt', 'utf8');
  const pkgJson = JSON.parse(fs.readFileSync('package.json', 'utf8'));

  const headerVer = (mainPhp.match(/^\s*\*\s*Version:\s*([^\s]+)/m) || [])[1];
  const constVer = (mainPhp.match(/define\(\s*'SOCIAL_DIGEST_VERSION'\s*,\s*'([^']+)'\s*\)/) || [])[1];
  const stableTag = (readmeTxt.match(/^Stable tag:\s*([^\s]+)/m) || [])[1];
  const pkgVer = pkgJson.version;

  const versions = {
    'social-digest.php header': headerVer,
    'SOCIAL_DIGEST_VERSION': constVer,
    'readme.txt Stable tag': stableTag,
    'package.json version': pkgVer,
  };

  const uniqueVersions = [...new Set(Object.values(versions))];
  if (uniqueVersions.length !== 1 || !uniqueVersions[0]) {
    console.error('  [FAIL] Version mismatch detected:', versions);
    allPassed = false;
  } else {
    const v = uniqueVersions[0];
    const hasChangelogEntry = new RegExp(`^=\\s*${v.replace(/\./g, '\\.')}\\s*=`, 'm').test(readmeTxt);
    if (!hasChangelogEntry) {
      console.error(`  [FAIL] Missing changelog entry '= ${v} =' in readme.txt`);
      allPassed = false;
    } else {
      console.log(`  [PASS] All version targets synchronized at ${v} with matching readme.txt changelog entry`);
    }
  }
} catch (err) {
  console.error(`  [FAIL] Version sync check error: ${err.message}`);
  allPassed = false;
}

// ==========================================
// 4. LIVE PHP REGRESSION TESTS (IF PHP CLI AVAILABLE)
// ==========================================
console.log(`\n[4/4] PHP Regression Test Suite:`);
if (fs.existsSync('tests/run-tests.php')) {
  let hasPhp = false;
  try {
    execFileSync('php', ['-v'], { stdio: 'ignore' });
    hasPhp = true;
  } catch (_) {
    hasPhp = false;
  }

  if (hasPhp) {
    try {
      const output = execFileSync('php', ['tests/run-tests.php'], { encoding: 'utf8' });
      process.stdout.write(output);
    } catch (err) {
      if (err.stdout) process.stdout.write(err.stdout);
      if (err.stderr) process.stderr.write(err.stderr);
      allPassed = false;
    }
  } else {
    console.log('  [INFO] PHP CLI not installed in this container — skipped live execution of tests/run-tests.php.');
    console.log('         Run `php tests/run-tests.php` locally or in Antigravity to execute all PHP regression tests.');
  }
} else {
  console.log('  [INFO] No tests/run-tests.php found.');
}

if (!allPassed) {
  console.error('\nVerification FAILED. Fix the issues above before releasing.');
  process.exit(1);
} else {
  console.log('\nAll automated verification checks passed.');
}
