"""Module and layer boundaries of wfo-hq (PLAN.md, section المعمارية).

  B1  Domain code uses no WordPress, $wpdb, globals, superglobals, clock, output or includes, and no Infrastructure class;
  B2  Application code follows B1 too, and uses no hooks, options or current user;
  B3  only Plugin.php and a module's own folder use that module's Infrastructure classes;
  B4  a wfohq_<table> name appears only in its owner's folder (tests/boundaries.json) and in wfo-hq/migrations/;
  B5  nothing updates, deletes, replaces or truncates audit_log;
  B6  a REST route with __return_true as its permission callback must be listed in public_routes;
  B7  migration files are numbered 0001 … with no gaps and the highest equals Migrations::LATEST;
  B8  a module uses another module's classes only if that module is in its "depends" (tests/boundaries.json).
Each rule is first run on a bad example of its own, so a rule that cannot fail fails the check.
Usage: python3 tests/check_boundaries.py
"""
import json, os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PLUGIN = os.path.join(ROOT, 'wfo-hq')
SRC = os.path.join(PLUGIN, 'src')
CONFIG = json.load(open(os.path.join(ROOT, 'tests', 'boundaries.json')))

PURE_BAD = [r'\$wpdb\b', r'\bwpdb\b', r'\bglobal\s+\$', r'\$GLOBALS\b', r'\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES|ENV)\b',
            r'(?<![\w>:$])time\s*\(\s*\)', r'(?<![\w>:$])date\s*\(', r'(?<![\w>:$])strtotime\s*\(', r'(?<![\w>:$])mktime\s*\(',
            r'new\s+\\?DateTime(?:Immutable)?\s*\(\s*\)', r"new\s+\\?DateTime(?:Immutable)?\s*\(\s*['\"]now['\"]",
            r'\becho\b', r'\bprint\b', r'\bexit\b', r'\bdie\b', r'\b(?:include|require)(?:_once)?\b',
            r'\b__\s*\(', r'\b_[xe]\s*\(', r'\\Infrastructure\\']
# A call to a function that is not PHP's own (WordPress's, or the plugin's procedural helpers). PHP's own list comes from php itself.
CALL = re.compile(r'(?<![\w>:$\\])\\?([a-z_][a-z0-9_]*)\s*\(', re.I)
KEYWORDS = {'if', 'elseif', 'while', 'for', 'foreach', 'switch', 'match', 'catch', 'function', 'fn', 'array', 'list', 'isset', 'unset',
            'empty', 'return', 'new', 'and', 'or', 'not', 'use', 'static', 'self', 'parent', 'clone', 'print', 'echo', 'exit', 'die', 'eval',
            'include', 'require', 'include_once', 'require_once', 'yield', 'throw', 'instanceof', 'declare'}
FORBIDDEN_PREFIXES = ('curl_', 'mysqli_', 'mysql_', 'pg_', 'sqlite_', 'socket_', 'stream_', 'ftp_', 'proc_', 'posix_', 'pcntl_', 'shm', 'sem_', 'msg_')
FORBIDDEN_BUILTINS = {'fsockopen', 'pfsockopen', 'file_get_contents', 'file', 'readfile', 'fwrite', 'fread', 'fgets', 'opendir', 'scandir', 'glob',
                      'exec', 'shell_exec', 'system', 'passthru', 'popen', 'mkdir', 'rmdir', 'rename', 'copy', 'touch', 'chmod', 'sleep', 'usleep',
                      'random_int', 'random_bytes', 'session_start', 'ob_start', 'flush', 'set_time_limit', 'ini_set', 'putenv', 'gethostbyname'} | {'time', 'date', 'strtotime', 'mktime', 'microtime', 'hrtime', 'gmdate', 'getenv', 'header', 'setcookie', 'error_log',
                      'mysqli_query', 'rand', 'mt_rand', 'uniqid', 'file_put_contents', 'fopen', 'unlink', 'mail', 'curl_exec'}


def php_builtins():
    try:
        out = subprocess.run(['php', '-r', 'echo json_encode(get_defined_functions()["internal"]);'], capture_output=True, text=True, check=True).stdout
        return {f.lower() for f in json.loads(out)}
    except Exception:
        sys.exit('check_boundaries.py needs php on the PATH (it reads the list of PHP\'s own functions).')


BUILTINS = php_builtins()
APP_BAD = PURE_BAD   # the list above already forbids hooks (add_/do_/apply_), options (get_/update_), the current user (wp_/get_current_)
SQL_WRITE = r'(?i)\b(?:UPDATE\s+[`\w{}$]*audit_log|DELETE\s+FROM\s+[`\w{}$]*audit_log|REPLACE\s+INTO\s+[`\w{}$]*audit_log|TRUNCATE\s+(?:TABLE\s+)?[`\w{}$]*audit_log)'
WPDB_WRITE = r"->\s*(?:update|delete|replace)\s*\(\s*[^;]*audit_log"
# In a file that names the audit_log table, any of these is a change to its rows (the table name may sit in a variable).
ANY_WRITE = r'(?i)\b(?:UPDATE|DELETE|REPLACE|TRUNCATE|DROP\s+TABLE|ALTER\s+TABLE|RENAME\s+TABLE)\b|->\s*(?:update|delete|replace)\s*\('
TABLE_REF = re.compile(r"""(?:wfohq_|table\(\s*['"])([a-z][a-z0-9_]*)""")
USE_INFRA = re.compile(r'WfoHq\\([A-Za-z0-9_]+)\\Infrastructure\\')
USE_MODULE = re.compile(r'WfoHq\\([A-Za-z0-9_]+)\\')
USE_GROUP = re.compile(r'use\s+\\?WfoHq\\\{([^}]*)\}')


COMMENT_OR_STRING = re.compile(r"'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\"|/\*.*?\*/|//[^\n]*|#(?!\[)[^\n]*", re.S)


def strip_comments(src):
    # Comments go, strings stay (a # or // inside a string is not a comment).
    def keep(m):
        t = m.group(0)
        return t if t[0] in '\'"' else '\n' * t.count('\n')
    return COMMENT_OR_STRING.sub(keep, src)


def pure_violations(src, rules):
    src = re.sub(r"if\s*\(\s*!\s*defined\(\s*'ABSPATH'\s*\)\s*\)\s*\{?\s*exit\s*;\s*\}?", '', src)
    found = [r for r in rules if re.search(r, src)]
    code = strip_strings(src)
    code = re.sub(r'\b(?:function\s+&?|new\s+|const\s+)\\?[\w\\]+', ';', code, flags=re.I)   # declarations and new Foo(): not calls
    for name in sorted({n.lower() for n in CALL.findall(code)}):
        if name in KEYWORDS:
            continue
        if name not in BUILTINS:
            found.append('calls %s() (not a PHP function: WordPress or global code)' % name)
        elif name in FORBIDDEN_BUILTINS or name.startswith(FORBIDDEN_PREFIXES):
            found.append('calls %s() (clock, environment, output or I/O)' % name)
    return found


def strip_strings(src):
    return re.sub(r"'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\"", "''", src, flags=re.S)


def table_names(src):
    return {t for t in TABLE_REF.findall(src) if t in CONFIG['tables']}


def php_files(base):
    for d, _, files in os.walk(base):
        for f in files:
            if f.endswith('.php'):
                yield os.path.join(d, f)


def rel(path):
    return os.path.relpath(path, PLUGIN).replace(os.sep, '/')


def owner_ok(path, table):
    r = rel(path)
    return r.startswith('migrations/') or r.startswith('src/' + CONFIG['tables'][table] + '/')


def infra_use_ok(path, module):
    r = rel(path)
    return r == 'src/Plugin.php' or r.startswith('src/' + module + '/')


def migration_problems(names, latest):
    nums, problems = [], []
    for n in names:
        m = re.match(r'^(\d{4})_[a-z0-9_]+\.php$', n)
        if not m:
            problems.append('bad migration file name ' + n)
            continue
        nums.append(int(m.group(1)))
    nums.sort()
    if nums != list(range(1, len(nums) + 1)):
        problems.append('migrations are not numbered 0001 … without gaps: %s' % nums)
    if (nums[-1] if nums else 0) != latest:
        problems.append('Migrations::LATEST is %d but the highest file is %d' % (latest, nums[-1] if nums else 0))
    return problems


def public_route_problems(src, allowed):
    out = []
    for m in re.finditer(r"register_rest_route\s*\(\s*[^,]+,\s*['\"]([^'\"]+)['\"]", src):
        block = src[m.start():m.start() + 1500]
        if '__return_true' in block and m.group(1) not in allowed:
            out.append('public REST route not in public_routes: ' + m.group(1))
    return out


def b5(src, r):
    if re.search(SQL_WRITE, src) or re.search(WPDB_WRITE, src):
        return True
    return 'audit_log' in table_names(src) and not r.startswith('migrations/') and bool(re.search(ANY_WRITE, src))


def b8(path, src):
    parts = rel(path).split('/')
    if len(parts) < 3 or parts[0] != 'src' or parts[1] not in CONFIG['modules']:
        return []
    mine = parts[1]
    allowed = set(CONFIG.get('depends', {}).get(mine, [])) | {mine}
    used = set(USE_MODULE.findall(src))
    for group in USE_GROUP.findall(src):   # use WfoHq\{Companies\Application\X, Plans\Domain\Y};
        used |= {part.strip().split('\\')[0] for part in group.split(',') if part.strip()}
    return sorted({m for m in used if m in CONFIG['modules'] and m not in allowed})


def self_test():
    bad_domain = "<?php namespace WfoHq\\Plans\\Domain; class X { function f() { global $wpdb; return time() + get_option('a'); } }"
    assert len(pure_violations(bad_domain, PURE_BAD)) >= 3, 'B1 cannot fail'
    assert pure_violations("<?php $d = new \\DateTimeImmutable(); echo 1;", PURE_BAD), 'B1 clock/output cannot fail'
    assert not pure_violations("<?php if (!defined('ABSPATH')) { exit; } final class Ok { public function f(\\DateTimeImmutable $now, array $a): int { return is_array($a) && is_string(get_class($this)) ? count($a) : max(1, intdiv(3, 2)); } }", PURE_BAD), 'B1 flags clean code'
    assert pure_violations("<?php class X { function f() { return sanitize_text_field('a') . wfo_helper(); } }", PURE_BAD), 'B1 misses a WordPress call'
    assert pure_violations("<?php class X { function f() { return \\microtime(true); } }", PURE_BAD), 'B1 misses a clock builtin'
    assert pure_violations("<?php class X { function f() { return curl_init('x') ?: mysqli_connect(); } }", PURE_BAD), 'B1 misses network or database I/O'
    assert not pure_violations("<?php final class P { public function __construct(private int $a) {} public function f(): object { return new Money(1); } }", PURE_BAD), 'B1 flags a constructor or new'
    assert pure_violations("<?php class S { function f() { add_action('x', 'y'); } }", APP_BAD), 'B2 cannot fail'
    assert not infra_use_ok(os.path.join(SRC, 'Billing', 'Application', 'X.php'), 'Companies'), 'B3 cannot fail'
    assert infra_use_ok(os.path.join(SRC, 'Plugin.php'), 'Companies'), 'B3 refuses Plugin.php'
    assert not owner_ok(os.path.join(SRC, 'Billing', 'Infrastructure', 'X.php'), 'audit_log'), 'B4 cannot fail'
    assert owner_ok(os.path.join(PLUGIN, 'migrations', '0001_x.php'), 'audit_log'), 'B4 refuses migrations'
    assert table_names("$db->table('audit_log')") == {'audit_log'}, 'B4 cannot see a table'
    assert re.search(SQL_WRITE, "DELETE FROM {$t}audit_log WHERE 1") and re.search(WPDB_WRITE, "$wpdb->delete($p . 'wfohq_audit_log', [])"), 'B5 cannot fail'
    assert not re.search(SQL_WRITE, "INSERT INTO audit_log"), 'B5 flags an insert'
    assert b5("$t = $db->table('audit_log'); $db->exec(\"DELETE FROM {$t} WHERE id = %d\", 1);", 'src/Platform/Audit/X.php'), 'B5 misses a table in a variable'
    assert not b5("$db->insert($db->table('audit_log'), $row, $f);", 'src/Platform/Audit/X.php'), 'B5 flags an insert'
    assert b5("$db->exec('UPDATE %i SET action = %s', $db->table('audit_log'), 'x');", 'src/Platform/Audit/X.php'), 'B5 misses UPDATE %i'
    assert b5("$t = $db->table('audit_log'); $db->exec('UPDATE ' . $t . ' SET x = 1');", 'src/Platform/Audit/X.php'), 'B5 misses a concatenated UPDATE'
    assert b5("$db->exec('DROP TABLE %i', $db->table('audit_log'));", 'src/Platform/Audit/X.php'), 'B5 misses DROP TABLE'
    assert 'DELETE' in strip_comments("$a = '#tag'; $db->exec('DELETE FROM x'); // gone"), 'strip_comments eats code after a # in a string'
    assert 'gone' not in strip_comments("$a = 1; // gone\n# also gone"), 'strip_comments keeps comments'
    assert public_route_problems("register_rest_route('wfo-hq/v1', '/x', ['permission_callback' => '__return_true']);", []), 'B6 cannot fail'
    assert b8(os.path.join(SRC, 'Plans', 'Application', 'X.php'), 'use WfoHq\\Companies\\Application\\CompanyService;') == ['Companies'], 'B8 cannot fail'
    assert b8(os.path.join(SRC, 'Plans', 'Domain', 'X.php'), 'use WfoHq\\{Companies\\Application\\CompanyService, Platform\\Db\\Db};') == ['Companies'], 'B8 misses a group use'
    assert b8(os.path.join(SRC, 'Companies', 'Application', 'X.php'), 'use WfoHq\\Plans\\Domain\\Plan; use WfoHq\\Platform\\Db\\Db;') == [], 'B8 refuses an allowed module or Platform'
    assert migration_problems(['0001_a.php', '0003_c.php'], 3) and migration_problems(['0001_a.php'], 2), 'B7 cannot fail'
    assert not migration_problems(['0001_a.php', '0002_b.php'], 2), 'B7 flags good files'


def main():
    self_test()
    problems = []
    modules = CONFIG['modules']
    for path in php_files(PLUGIN):
        src = strip_comments(open(path, encoding='utf-8').read())
        r = rel(path)
        parts = r.split('/')
        if len(parts) > 3 and parts[0] == 'src' and parts[1] in modules:
            layer = parts[2]
            if layer == 'Domain':
                problems += ['%s: B1 %s' % (r, v) for v in pure_violations(src, PURE_BAD)]
            elif layer == 'Application':
                problems += ['%s: B2 %s' % (r, v) for v in pure_violations(src, APP_BAD)]
        for module in set(USE_INFRA.findall(src)):
            if not infra_use_ok(path, module):
                problems.append('%s: B3 uses %s\\Infrastructure' % (r, module))
        for table in table_names(src):
            if not owner_ok(path, table):
                problems.append('%s: B4 names table %s, owned by %s' % (r, table, CONFIG['tables'][table]))
        if b5(src, r):
            problems.append('%s: B5 changes or deletes audit_log rows' % r)
        problems += ['%s: B6 %s' % (r, p) for p in public_route_problems(src, CONFIG['public_routes'])]
        problems += ['%s: B8 uses module %s, not in its depends' % (r, m) for m in b8(path, src)]

    latest = int(re.search(r'const\s+LATEST\s*=\s*(\d+)', open(os.path.join(SRC, 'Platform', 'Migrations', 'Migrations.php')).read()).group(1))
    names = [n for n in os.listdir(os.path.join(PLUGIN, 'migrations')) if n.endswith('.php') and n != 'index.php']
    problems += ['B7 ' + p for p in migration_problems(names, latest)]

    if problems:
        print('\n'.join(problems))
        print('%d boundary problem(s). See PLAN.md, section المعمارية.' % len(problems))
        sys.exit(1)
    print('Boundaries OK (%d PHP files, migrations up to %04d).' % (sum(1 for _ in php_files(PLUGIN)), latest))


if __name__ == '__main__':
    main()
