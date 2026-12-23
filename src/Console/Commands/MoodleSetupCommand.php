<?php

namespace KoderiaCreativeLab\MoodleBridge\Console\Commands;

use Illuminate\Console\Command;
use KoderiaCreativeLab\MoodleBridge\Services\MoodleService;

class MoodleSetupCommand extends Command
{
    protected $signature = 'moodle:setup
                            {--host= : Moodle server SSH host}
                            {--port= : Moodle server SSH port}
                            {--user= : SSH username}
                            {--key= : Path to SSH private key}
                            {--moodle-path= : Absolute path to Moodle webroot on the server}
                            {--php-bin=php : PHP CLI binary on the Moodle server}
                            {--web-user= : Optional OS user to run PHP CLI as (e.g. www-data)}
                            {--service-user= : Moodle username to authorize and issue the REST token for}';

    protected $description = 'Connect to Moodle server via SSH, configure Web Services, REST protocol, External Service, wsfunctions, token, and auth_userkey SSO.';

    public function handle(): int
    {
        if ($this->confirm('Generate and run Laravel migrations for your Moodle user/course models now?', true)) {
            $this->call('moodle:install');
        }

        $host        = trim((string) ($this->option('host') ?: $this->ask('Moodle SSH Host (IP or domain)')));
        $port        = (int) ($this->option('port') ?: $this->ask('SSH Port', '22'));
        $sshUser     = trim((string) ($this->option('user') ?: $this->ask('SSH Username', 'root')));
        $keyPath     = $this->option('key');
        $moodlePath  = rtrim(trim((string) ($this->option('moodle-path') ?: $this->ask('Moodle Webroot Path on Server', '/var/www/html/moodle'))), '/');
        $phpBin      = $this->option('php-bin') ?: 'php';
        $webUser     = $this->option('web-user') !== null ? $this->option('web-user') : (string) $this->ask('Run Moodle CLI as OS user (leave blank for current SSH user)', '');
        $serviceUser = trim((string) ($this->option('service-user') ?: $this->ask('Moodle username for Web Service token', 'admin')));

        $ssh = $this->createSshClient($host, $port);

        if ($keyPath) {
            if (!file_exists($keyPath)) {
                $this->error("SSH key not found at: {$keyPath}");
                return self::FAILURE;
            }
            $passphrase = $this->secret('SSH Key Passphrase (leave blank if none)');
            $key = $this->loadPrivateKey(file_get_contents($keyPath), $passphrase ?: false);
            $loggedIn = $ssh->login($sshUser, $key);
        } else {
            $authType = $this->choice('SSH Authentication Method', ['password', 'key'], 'password');
            if ($authType === 'key') {
                $resolvedKeyPath = $this->ask('Path to SSH private key', ($_SERVER['HOME'] ?? '~') . '/.ssh/id_rsa');
                if (!file_exists($resolvedKeyPath)) {
                    $this->error("SSH key not found at: {$resolvedKeyPath}");
                    return self::FAILURE;
                }
                $passphrase = $this->secret('SSH Key Passphrase (leave blank if none)');
                $key = $this->loadPrivateKey(file_get_contents($resolvedKeyPath), $passphrase ?: false);
                $loggedIn = $ssh->login($sshUser, $key);
            } else {
                $password = $this->secret('SSH Password');
                $loggedIn = $ssh->login($sshUser, $password);
            }
        }

        if (!$loggedIn) {
            $this->error("SSH authentication failed for {$sshUser}@{$host}:{$port}. " . ($ssh->getLastError() ?: ''));
            return self::FAILURE;
        }

        $this->info("Connected to {$sshUser}@{$host}:{$port}. Provisioning Moodle...");

        $serviceName  = (string) config('moodle.service_name', 'Laravel Portal Bridge');
        $functions    = (array) config('moodle.ws_functions', []);
        $appUrl       = rtrim((string) $this->ask('Public Laravel APP_URL for OAuth 2 SSO callbacks', (string) config('app.url', 'http://localhost:8000')), '/');
        $oauthPrefix  = trim((string) config('moodle.oauth.route_prefix', 'oauth/moodle'), '/');
        $issuerName   = (string) config('moodle.oauth.issuer_name', 'Portal SSO');
        $clientId     = (string) (config('moodle.oauth.client_id') ?: bin2hex(random_bytes(16)));
        $clientSecret = (string) (config('moodle.oauth.client_secret') ?: bin2hex(random_bytes(32)));

        $script = $this->buildProvisionScript($moodlePath, $serviceName, $serviceUser, $functions, [
            'app_url'       => $appUrl,
            'oauth_prefix'  => $oauthPrefix,
            'issuer_name'   => $issuerName,
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
        ]);

        $remoteFile = '/tmp/laravel_moodle_setup_' . bin2hex(random_bytes(6)) . '.php';
        $encoded    = base64_encode($script);

        try {
            $ssh->exec("echo " . escapeshellarg($encoded) . " | base64 -d > " . escapeshellarg($remoteFile));

            $cmd = escapeshellcmd($phpBin) . ' ' . escapeshellarg($remoteFile);
            if (!empty($webUser)) {
                $cmd = 'sudo -u ' . escapeshellarg($webUser) . ' ' . $cmd;
            }

            $output = trim((string) $ssh->exec($cmd));
            $exit   = $ssh->getExitStatus();
        } finally {
            $ssh->exec('rm -f ' . escapeshellarg($remoteFile));
        }

        $result = json_decode($output, true);

        if ($exit !== 0 || !is_array($result) || empty($result['ok'])) {
            $this->error('Moodle provisioning failed.');
            $this->line($output);
            return self::FAILURE;
        }

        $this->info('Moodle configured successfully!');
        $this->table(
            ['Setting', 'Value'],
            [
                ['Site Name', $result['site_name'] ?? 'N/A'],
                ['Moodle URL (LMS_URL)', $result['wwwroot'] ?? 'N/A'],
                ['Web Service Token (LMS_TOKEN)', $result['token'] ?? 'N/A'],
                ['External Service ID', $result['service_id'] ?? 'N/A'],
                ['Functions Registered', $result['functions_count'] ?? 0],
                ['OAuth 2 Issuer ID (MOODLE_OAUTH_ISSUER_ID)', $result['oauth_issuer_id'] ?? 'N/A'],
                ['auth_userkey SSO Installed', !empty($result['userkey_installed']) ? 'Yes (configured)' : 'No (using OAuth 2)'],
            ]
        );

        if ($this->confirm('Update your local .env with Moodle REST & OAuth 2 SSO settings?', true)) {
            $envUpdates = [
                'LMS_URL'   => $result['wwwroot'],
                'LMS_TOKEN' => $result['token'],
            ];
            if (!empty($result['oauth_issuer_id'])) {
                $envUpdates['MOODLE_SSO_DRIVER']         = 'oauth2';
                $envUpdates['MOODLE_OAUTH_ISSUER_ID']    = (string) $result['oauth_issuer_id'];
                $envUpdates['MOODLE_OAUTH_CLIENT_ID']    = $clientId;
                $envUpdates['MOODLE_OAUTH_CLIENT_SECRET'] = $clientSecret;
            }
            $this->writeEnvValues($envUpdates);
            $this->info('Updated .env with LMS_URL, LMS_TOKEN, and OAuth 2 SSO credentials.');
        }

        $this->info('Verifying live REST connection...');
        $moodle = new MoodleService($result['wwwroot'], $result['token']);
        $siteInfo = $moodle->getSiteInfo();

        if ($siteInfo && !empty($siteInfo['sitename'])) {
            $this->info("Connection verified! Connected to: {$siteInfo['sitename']}");
            return self::SUCCESS;
        }

        $this->warn('Moodle CLI succeeded, but live HTTP check could not reach ' . ($result['wwwroot'] ?? 'Moodle'));
        return self::SUCCESS;
    }

    /**
     * Build the self-contained Moodle CLI PHP script executed on the Moodle server.
     */
    public function buildProvisionScript(
        string $moodlePath,
        string $serviceName,
        string $serviceUser,
        array $functions,
        array $oauth = []
    ): string {
        $moodlePathExport  = var_export($moodlePath, true);
        $serviceNameExport = var_export($serviceName, true);
        $serviceUserExport = var_export($serviceUser, true);
        $functionsExport   = var_export(array_values($functions), true);
        $appUrlExport      = var_export((string) ($oauth['app_url'] ?? 'http://localhost:8000'), true);
        $oauthPrefixExport = var_export((string) ($oauth['oauth_prefix'] ?? 'oauth/moodle'), true);
        $issuerNameExport  = var_export((string) ($oauth['issuer_name'] ?? 'Portal SSO'), true);
        $clientIdExport    = var_export((string) ($oauth['client_id'] ?? ''), true);
        $clientSecretExport = var_export((string) ($oauth['client_secret'] ?? ''), true);

        return <<<PHP
<?php
define('CLI_SCRIPT', true);
\$moodleRoot = {$moodlePathExport};
if (!file_exists(\$moodleRoot . '/config.php')) {
    echo json_encode(['ok' => false, 'error' => 'config.php not found at ' . \$moodleRoot]);
    exit(1);
}
require(\$moodleRoot . '/config.php');
require_once(\$CFG->libdir . '/clilib.php');

global \$DB, \$CFG;

set_config('enablewebservices', 1);

\$protocols = array_filter(array_map('trim', explode(',', (string) (\$CFG->webserviceprotocols ?? ''))));
if (!in_array('rest', \$protocols, true)) {
    \$protocols[] = 'rest';
}
set_config('webserviceprotocols', implode(',', \$protocols));

\$serviceName = {$serviceNameExport};
\$shortname   = preg_replace('/[^a-z0-9_]/', '_', strtolower(\$serviceName));
\$service     = \$DB->get_record('external_services', ['shortname' => \$shortname]);

if (!\$service) {
    \$service = (object) [
        'name'               => \$serviceName,
        'shortname'          => \$shortname,
        'enabled'            => 1,
        'requiredcapability' => '',
        'restrictedusers'    => 1,
        'downloadfiles'      => 1,
        'uploadfiles'        => 1,
        'timecreated'        => time(),
        'timemodified'       => time(),
    ];
    \$service->id = \$DB->insert_record('external_services', \$service);
} else {
    \$service->enabled      = 1;
    \$service->timemodified = time();
    \$DB->update_record('external_services', \$service);
}

\$functions = {$functionsExport};
\$added = 0;
foreach (\$functions as \$fn) {
    if (!\$DB->record_exists('external_services_functions', ['externalserviceid' => \$service->id, 'functionname' => \$fn])) {
        \$DB->insert_record('external_services_functions', (object) [
            'externalserviceid' => \$service->id,
            'functionname'      => \$fn,
        ]);
        \$added++;
    }
}

\$user = \$DB->get_record('user', ['username' => {$serviceUserExport}, 'deleted' => 0]);
if (!\$user) {
    echo json_encode(['ok' => false, 'error' => 'Moodle user not found: ' . {$serviceUserExport}]);
    exit(1);
}

if (!\$DB->record_exists('external_services_users', ['externalserviceid' => \$service->id, 'userid' => \$user->id])) {
    \$DB->insert_record('external_services_users', (object) [
        'externalserviceid' => \$service->id,
        'userid'            => \$user->id,
        'iprestriction'     => '',
        'validuntil'        => 0,
        'timecreated'       => time(),
    ]);
}

\$tokenRecord = \$DB->get_record('external_tokens', [
    'externalserviceid' => \$service->id,
    'userid'            => \$user->id,
    'tokentype'         => 0,
]);

if (!\$tokenRecord) {
    \$tokenValue = md5(uniqid(rand(), true)) . md5(uniqid(rand(), true));
    \$tokenValue = substr(\$tokenValue, 0, 32);
    \$DB->insert_record('external_tokens', (object) [
        'token'             => \$tokenValue,
        'privatetoken'      => null,
        'tokentype'         => 0,
        'userid'            => \$user->id,
        'externalserviceid' => \$service->id,
        'sid'               => null,
        'contextid'         => 1,
        'creatorid'         => \$user->id,
        'iprestriction'     => '',
        'validuntil'        => 0,
        'timecreated'       => time(),
        'lastaccess'        => 0,
    ]);
} else {
    \$tokenValue = \$tokenRecord->token;
}

\$userkeyInstalled = is_dir(\$moodleRoot . '/auth/userkey');
if (\$userkeyInstalled) {
    \$auths = array_filter(array_map('trim', explode(',', (string) (\$CFG->auth ?? 'manual'))));
    if (!in_array('userkey', \$auths, true)) {
        \$auths[] = 'userkey';
        set_config('auth', implode(',', \$auths));
    }
    set_config('mappingfield', 'username', 'auth_userkey');
    set_config('iprestriction', 0, 'auth_userkey');
    set_config('keylifetime', 60, 'auth_userkey');
}

// Configure built-in Moodle OAuth 2 (auth_oauth2)
\$oauthIssuerId = null;
\$clientId      = {$clientIdExport};
\$clientSecret  = {$clientSecretExport};
if (\$clientId !== '' && \$clientSecret !== '') {
    \$auths = array_filter(array_map('trim', explode(',', (string) (\$CFG->auth ?? 'manual'))));
    if (!in_array('oauth2', \$auths, true)) {
        \$auths[] = 'oauth2';
        set_config('auth', implode(',', \$auths));
    }

    \$issuerName = {$issuerNameExport};
    \$issuer     = \$DB->get_record('oauth2_issuer', ['name' => \$issuerName]);
    if (!\$issuer) {
        \$issuer = (object) [
            'timecreated'         => time(),
            'timemodified'        => time(),
            'usermodified'        => \$user->id,
            'name'                => \$issuerName,
            'image'               => '',
            'baseurl'             => {$appUrlExport},
            'clientid'            => \$clientId,
            'clientsecret'        => \$clientSecret,
            'loginscopes'         => 'openid profile email',
            'loginscopesoffline'  => 'openid profile email',
            'loginparams'         => '',
            'loginparamsoffline'  => '',
            'alloweddomains'      => '',
            'sortorder'           => 0,
            'enabled'             => 1,
            'showonloginpage'     => 1,
            'basicauth'           => 0,
            'requireconfirmation' => 0,
            'servicetype'         => 'custom',
        ];
        \$issuer->id = \$DB->insert_record('oauth2_issuer', \$issuer);
    } else {
        \$issuer->baseurl      = {$appUrlExport};
        \$issuer->clientid     = \$clientId;
        \$issuer->clientsecret = \$clientSecret;
        \$issuer->enabled      = 1;
        \$issuer->timemodified = time();
        \$DB->update_record('oauth2_issuer', \$issuer);
    }
    \$oauthIssuerId = (int) \$issuer->id;

    \$base = rtrim({$appUrlExport}, '/') . '/' . trim({$oauthPrefixExport}, '/');
    \$endpoints = [
        'authorization_endpoint' => \$base . '/authorize',
        'token_endpoint'         => \$base . '/token',
        'userinfo_endpoint'      => \$base . '/userinfo',
    ];
    foreach (\$endpoints as \$epName => \$epUrl) {
        \$ep = \$DB->get_record('oauth2_endpoint', ['issuerid' => \$oauthIssuerId, 'name' => \$epName]);
        if (!\$ep) {
            \$DB->insert_record('oauth2_endpoint', (object) [
                'timecreated'  => time(),
                'timemodified' => time(),
                'usermodified' => \$user->id,
                'name'         => \$epName,
                'url'          => \$epUrl,
                'issuerid'     => \$oauthIssuerId,
            ]);
        } else {
            \$ep->url          = \$epUrl;
            \$ep->timemodified = time();
            \$DB->update_record('oauth2_endpoint', \$ep);
        }
    }

    \$mappings = [
        'username'  => 'username',
        'email'     => 'email',
        'firstname' => 'firstname',
        'lastname'  => 'lastname',
    ];
    foreach (\$mappings as \$external => \$internal) {
        if (!\$DB->record_exists('oauth2_user_field_mapping', ['issuerid' => \$oauthIssuerId, 'internalfield' => \$internal])) {
            \$DB->insert_record('oauth2_user_field_mapping', (object) [
                'timecreated'   => time(),
                'timemodified'  => time(),
                'usermodified'  => \$user->id,
                'issuerid'      => \$oauthIssuerId,
                'externalfield' => \$external,
                'internalfield' => \$internal,
            ]);
        }
    }
}

\$site = \$DB->get_record('course', ['id' => 1]);

echo json_encode([
    'ok'                => true,
    'site_name'         => \$site ? \$site->fullname : 'Moodle',
    'wwwroot'           => \$CFG->wwwroot,
    'service_id'        => (int) \$service->id,
    'token'             => \$tokenValue,
    'functions_count'   => count(\$functions),
    'functions_added'   => \$added,
    'oauth_issuer_id'   => \$oauthIssuerId,
    'userkey_installed' => \$userkeyInstalled,
]);
PHP;
    }

    /**
     * Instantiate an SSH2 client compatible with phpseclib v3 and v4.
     *
     * @return \phpseclib4\Net\SSH2|\phpseclib3\Net\SSH2
     */
    protected function createSshClient(string $host, int $port): object
    {
        if (class_exists(\phpseclib4\Net\SSH2::class)) {
            return new \phpseclib4\Net\SSH2($host, $port);
        }

        if (class_exists(\phpseclib3\Net\SSH2::class)) {
            return new \phpseclib3\Net\SSH2($host, $port);
        }

        throw new \RuntimeException('Neither phpseclib v4 nor v3 SSH2 class is available.');
    }

    /**
     * Load an SSH private key using phpseclib v3 or v4.
     */
    protected function loadPrivateKey(string $keyContents, string|false $passphrase = false): object
    {
        if (class_exists(\phpseclib4\Crypt\PublicKeyLoader::class)) {
            return \phpseclib4\Crypt\PublicKeyLoader::load($keyContents, $passphrase);
        }

        if (class_exists(\phpseclib3\Crypt\PublicKeyLoader::class)) {
            return \phpseclib3\Crypt\PublicKeyLoader::load($keyContents, $passphrase);
        }

        throw new \RuntimeException('Neither phpseclib v4 nor v3 PublicKeyLoader class is available.');
    }

    protected function writeEnvValues(array $values): void
    {
        $envPath = base_path('.env');
        if (!file_exists($envPath)) {
            return;
        }

        $content = file_get_contents($envPath);
        foreach ($values as $key => $value) {
            $line = "{$key}='{$value}'";
            if (preg_match("/^{$key}=.*/m", $content)) {
                $content = preg_replace("/^{$key}=.*/m", $line, $content);
            } else {
                $content .= PHP_EOL . $line;
            }
        }

        file_put_contents($envPath, $content);
    }
}
