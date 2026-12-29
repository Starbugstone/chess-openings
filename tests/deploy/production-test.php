<?php
/** Host-independent checks for private production configuration and backup lifecycle. */
declare(strict_types=1);
require __DIR__.'/../../scripts/deploy/production.php';
require __DIR__.'/../../scripts/o2switch/deploy.php';
require __DIR__.'/../../scripts/o2switch/target.php';

function assertProduction(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$env = ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => bin2hex(random_bytes(32)), 'DEFAULT_URI' => 'https://chess-club.fr', 'MAILER_DSN' => 'smtp://sender:safe-password@smtp.chess-club.fr:587?require_tls=true', 'MAIL_FROM' => 'Chess Openings <hello@chess-club.fr>', 'DATABASE_URL' => 'mysql://chess:pa%25ss%24%22%5Cword@db:3306/chess?charset=utf8mb4'];
assertProduction(file_get_contents(__DIR__.'/../../backend/.env.prod.example') === file_get_contents(__DIR__.'/../../scripts/o2switch/app.env.example'), 'Production environment templates must stay in sync');
ProductionPreparation::validate($env);
foreach (['smtp://localhost:25', 'smtp://127.0.0.1:25', 'sendmail://default'] as $local) {
    try { ProductionPreparation::validate(array_replace($env, ['MAILER_DSN' => $local])); throw new LogicException('Expected default local mail rejection'); }
    catch (RuntimeException) {}
    ProductionPreparation::validate(array_replace($env, ['MAILER_DSN' => $local, 'ALLOW_LOCAL_MAIL_TRANSPORT' => '1']));
}
foreach (['null://null', 'smtp://mailpit:1025', 'smtp://smtp.REPLACE_HOST:587'] as $invalid) {
    try { ProductionPreparation::validate(array_replace($env, ['MAILER_DSN' => $invalid, 'ALLOW_LOCAL_MAIL_TRANSPORT' => '1'])); throw new LogicException('Expected placeholder mail rejection even with opt-in'); }
    catch (RuntimeException) {}
}
foreach (['APP_SECRET' => 'local-development-only', 'APP_ENV' => 'dev', 'APP_DEBUG' => '1', 'DEFAULT_URI' => 'http://chess-club.fr', 'MAILER_DSN' => 'null://null', 'MAIL_FROM' => 'Chess Openings <no-reply@example.test>'] as $key => $value) {
    try { ProductionPreparation::validate(array_replace($env, [$key => $value])); throw new LogicException("Expected invalid $key rejection"); }
    catch (RuntimeException) {}
}
// Preprod: its own origin, database and mailbox. Neither target accepts the other's environment.
$config = ChessTarget::config('preprod', '/home/account/apps/chess-openings-preprod', PHP_BINARY);
$preprod = array_replace($env, ['SITE_STAGE' => 'preprod', 'DEFAULT_URI' => $config['url'], 'DATABASE_URL' => 'mysql://acct_chesspreprod:safe@localhost:3306/acct_chesspreprod?charset=utf8mb4', 'MAILER_DSN' => 'null://null']);
ProductionPreparation::validate($preprod, $config);
ProductionPreparation::validate(array_replace($preprod, ['MAILER_DSN' => $env['MAILER_DSN'], 'PREPROD_MAIL_RECIPIENT' => 'tester@chess-club.fr']), $config);
ProductionPreparation::validate($env, ['branch' => 'main', 'url' => 'https://chess-club.fr']);
foreach ([
    'production environment on preprod' => [$env, $config],
    'preprod environment on production' => [$preprod, ['branch' => 'main', 'url' => $config['url']]],
    'preprod environment without a target configuration' => [$preprod, []],
    'production origin' => [array_replace($preprod, ['DEFAULT_URI' => 'https://chessopening.starbugstone.com']), $config],
    'production database' => [array_replace($preprod, ['DATABASE_URL' => 'mysql://acct_chesspreprod:safe@localhost:3306/acct_chess']), $config],
    'production database user' => [array_replace($preprod, ['DATABASE_URL' => 'mysql://acct_chess:safe@localhost:3306/acct_chesspreprod']), $config],
    'SMTP without a test mailbox' => [array_replace($preprod, ['MAILER_DSN' => $env['MAILER_DSN']]), $config],
] as $case => [$candidate, $target]) {
    try { ProductionPreparation::validate($candidate, $target); throw new LogicException("Expected refusal: $case"); }
    catch (RuntimeException) {}
}
$template = file_get_contents(__DIR__.'/../../scripts/o2switch/preprod.env.example');
assertProduction(str_contains($template, "\nDEFAULT_URI=$config[url]\n"), 'The preprod environment template must match its target');
$root = sys_get_temp_dir().'/chess-production-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    $binary = "$root/dump";
    // A faithful process boundary: credentials are read only from a private file,
    // stdout is the SQL snapshot, and argv contains no database password.
    file_put_contents($binary, '#!'.PHP_BINARY."\n". <<<'DUMP'
<?php
$options = substr($argv[1], strlen('--defaults-extra-file='));
if ((fileperms($options) & 0777) !== 0600 || !str_contains(file_get_contents($options), 'password="pa%ss$\"\\\\word"')) exit(7);
if (!in_array('--single-transaction', $argv, true) || !in_array('--skip-lock-tables', $argv, true)) exit(8);
echo "-- disposable database snapshot\nCREATE TABLE example (id INT);\n";
DUMP);
    chmod($binary, 0700);
    for ($i = 0; $i < 5; ++$i) ProductionPreparation::backup($env, $root, $binary);
    $backups = glob("$root/backups/*.sql");
    assertProduction(count($backups) === 3, 'Keep exactly three successful snapshots');
    assertProduction((fileperms("$root/backups") & 0777) === 0700, 'Backup directory is private');
    foreach ($backups as $backup) {
        assertProduction((fileperms($backup) & 0777) === 0600 && str_contains(file_get_contents($backup), 'CREATE TABLE'), 'SQL snapshots are private and complete');
    }
    foreach ($backups as $backup) touch($backup, time() - 31 * 86400);
    $manual = "$root/backups/manual-export.sql";
    file_put_contents($manual, '-- outside automatic snapshot lifecycle');
    ProductionPreparation::backup($env, $root, $binary);
    assertProduction(count(glob("$root/backups/*.sql")) === 2 && file_exists($manual), 'Expired snapshots are removed even below the count limit; manual dumps are preserved');
    foreach ($backups as $expired) assertProduction(!file_exists($expired), 'Snapshots must not exceed 30-day retention');
    $backups = glob("$root/backups/*.sql");
    file_put_contents($binary, "#!/bin/sh\nexit 1\n");
    try { ProductionPreparation::backup($env, $root, $binary); throw new LogicException('Expected failed dump rejection'); }
    catch (RuntimeException) {}
    assertProduction(glob("$root/backups/*.sql") === $backups, 'A failed backup preserves the previous good snapshots');
    assertProduction(count(glob("$root/backups/.*")) === 2, 'Transient password and partial dump files are removed');
} finally {
    HostingDeployer::removeTree($root);
}
echo "Production preparation checks passed: required SMTP/sender/HTTPS/secret, private dump options, bounded snapshots and fail-closed backup cleanup.\n";
