<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');

if (!CLI)
    die('not in cli mode');


/********************/
/* Account creation */
/********************/

CLISetup::registerUtility(new class extends UtilityScript
{
    public array $argvOpts = ['a'];
    public int   $optGroup = CLISetup::OPT_GRP_SETUP;

    public const string COMMAND      = 'account';
    public const string DESCRIPTION  = 'Create an account with admin privileges.';
    public const string APPENDIX     = ' [name [password [email]]]';
    public const string PROMPT       = 'Please create your admin account.';
    public const string NOTE_ERROR   = 'There is no user with administrator privileges in the DB.';

    public const array  REQUIRED_DB  = [DB_AOWOW];

    public const bool   USE_CLI_ARGS = true;

    private array $fields = array(
        'name'  => ['Username',         false],
        'pass1' => ['Enter Password',   true ],
        'pass2' => ['Confirm Password', true ],
        'email' => ['Email (optional)', false]
    );

    // args: username, password, email, null // iiin
    public function run(array &$args) : bool
    {
        Lang::load(Locale::EN);

        $name  = $args[0] ?? '';
        $passw = $args[1] ?? '';
        $email = $args[2];

        if (Util::validateUsername($name))
            unset($this->fields['name']);
        else
            $name = '';

        if (Util::validatePassword($passw))
        {
            unset($this->fields['pass1']);
            unset($this->fields['pass2']);
        }
        else
            $passw = '';

        if (Util::validateEmail($email))
            unset($this->fields['email']);
        else
            $email = '';

        if ($this->fields && CLI::read($this->fields, $uiAccount) && $uiAccount)
        {
            CLI::write();

            if (!$name && !Util::validateUsername($uiAccount['name'], $e) && $e)
                CLI::write(Lang::account($e == 1 ? 'errNameLength' : 'errNameChars'), Log::LEVEL_ERROR);
            else if (!$name)
                $name = $uiAccount['name'];

            if (!$passw && !Util::validatePassword($uiAccount['pass1'], $e) && $e)
                CLI::write($e == 1 ? Lang::account('errPassLength') : Lang::main('intError'), Log::LEVEL_ERROR);
            else if (!$passw && $uiAccount['pass1'] != $uiAccount['pass2'])
                CLI::write(Lang::account('passMismatch'), Log::LEVEL_ERROR);
            else if (!$passw)
                $passw = $uiAccount['pass1'];

            if (!$email && !empty($uiAccount['email']) && Util::validateEmail($uiAccount['email']))
                $email = $uiAccount['email'];
            else if (!$email && empty($uiAccount['email']))
            {
                $email = Cfg::get('CONTACT_EMAIL');
                CLI::write('[account] no email given, using default: ' . Cfg::get('CONTACT_EMAIL'), Log::LEVEL_INFO);
            }
        }
        else if ($this->fields)
        {
            CLI::write();
            CLI::write("[account] admin creation aborted", Log::LEVEL_INFO);
            CLI::write();
            return true;
        }

        if (!$name || !$passw || !$email)
            return false;

        if ($username = DB::Aowow()->selectCell('SELECT `username` FROM ::account WHERE (LOWER(`username`) = LOWER(%s) OR LOWER(`email`) = LOWER(%s)) AND (`status` <> %i OR (`status` = %i AND `statusTimer` > UNIX_TIMESTAMP()))', $name, $email, ACC_STATUS_NEW, ACC_STATUS_NEW))
        {
            CLI::write('[account] ' . (Util::lower($name) == Util::lower($username) ? Lang::account('nameInUse') : Lang::account('mailInUse')), Log::LEVEL_ERROR);
            CLI::write();
            return false;
        }

        if (DB::Aowow()->qry('REPLACE INTO ::account (`login`, `passHash`, `username`, `joindate`, `email`, `userGroups`, `userPerms`) VALUES (%s, %s, %s, UNIX_TIMESTAMP(), %s, %i, 1)',
            $name, User::hashCrypt($passw), $name, $email, U_GROUP_ADMIN))
        {
            $newId = DB::Aowow()->selectCell('SELECT `id` FROM ::account WHERE LOWER(`username`) = LOWER(%s)', $name);
            Util::gainSiteReputation($newId, SITEREP_ACTION_REGISTER);

            CLI::write("[account] admin ".$name." created successfully", Log::LEVEL_OK);
            CLI::write();

            return true;
        }

        CLI::write('[account] ' . Lang::main('intError'), Log::LEVEL_ERROR);
        CLI::write();

        return false;
    }

    public function test(?array &$error = []) : bool
    {
        $error = [];
        return !!DB::Aowow()->selectCell('SELECT `id` FROM ::account WHERE `userPerms` = 1');
    }
});

?>
