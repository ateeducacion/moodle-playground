import { escapePhp } from "../blueprint/php/helpers.js";
import { MOOSH_ROOT } from "../shared/console-commands.js";

const MOODLE_ROOT = "/www/moodle";

/** PHP that runs a command of moosh and exits with its code. */
export function buildMooshScript(name, args, webRoot) {
  const argv = [
    "moosh",
    name,
    // Before what the user typed, so that they stay options after a "--".
    `--moodle-path=${webRoot}`,
    // PHP has no POSIX functions here, and all the files have one owner.
    "--no-user-check",
    "--no-ansi",
    "--no-interaction",
    ...args,
  ];
  return `${buildCliProlog(argv, webRoot)}
require '${MOOSH_ROOT}/vendor/autoload.php';
(new \\Moosh2\\Application())->run();
`;
}

/** PHP that runs an official script, such as "admin/cli/cfg.php". */
export function buildAdminScript(name, args) {
  return `${buildCliProlog([name, ...args], MOODLE_ROOT)}
require '${MOODLE_ROOT}/${escapePhp(name)}';
`;
}

// What PHP does by itself on a command line. The arguments are data: in a PHP
// string with double quotes, "$" would be read as a variable.
function buildCliProlog(argv, directory) {
  const json = escapePhp(JSON.stringify(argv));
  return `<?php
// The pages keep their OPcache file cache (ADR-0043): this run adds nothing.
ini_set('opcache.enable', '0');
$_SERVER['argv'] = $GLOBALS['argv'] = json_decode('${json}', true);
$_SERVER['argc'] = $GLOBALS['argc'] = count($_SERVER['argv']);
chdir('${directory}');
// The console has no input: what asks for it reads an empty line.
defined('STDIN') || define('STDIN', fopen('php://memory', 'r'));
defined('STDOUT') || define('STDOUT', fopen('php://output', 'w'));
defined('STDERR') || define('STDERR', fopen('php://stderr', 'w'));`;
}
