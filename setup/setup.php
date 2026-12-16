<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');

if (!CLI)
    die('not in cli mode');


require_once 'includes/setup/timer.class.php';
require_once 'includes/setup/datatypes/primitives.php';
require_once 'includes/setup/files/binaryfile.class.php';
require_once 'includes/setup/files/dbcfile.class.php';
require_once 'includes/setup/files/blp2file.class.php';

require_once 'setup/tools/setupScript.class.php';
require_once 'setup/tools/utilityScript.class.php';
require_once 'setup/tools/CLISetup.class.php';
require_once 'setup/tools/dbcreader.class.php';

CLISetup::init();
CLISetup::loadScripts();

if (CLISetup::getOpt('help'))
{
    CLISetup::writeCLIHelp(true);
    exit(EXIT_OK);
}
if (!CLISetup::getOpt(1 << CLISetup::OPT_GRP_SETUP | 1 << CLISetup::OPT_GRP_UTIL))
{
    CLISetup::writeCLIHelp();
    exit(EXIT_OK);
}

if (CLISetup::getOpt('delete'))                             // generated with TEMPORARY keyword. Manual deletion is not needed
    CLI::write('generated dbc_* - tables are temporary!', Log::LEVEL_INFO);

CLISetup::runInitial($status);
fwrite(STDOUT, PHP_EOL);
fwrite(STDERR, PHP_EOL);
exit($status);

?>
