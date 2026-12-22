<?php

declare(strict_types=1);

use League\OAuth2\Client\Provider\GenericProvider;
use PHPUnit\Framework\TestCase;
use TeampassClasses\OAuth2Controller\OAuth2Controller;
use TheNetworg\OAuth2\Client\Provider\Azure;

/**
 * Generic OpenID Connect provider support of OAuth2Controller (PR #5445).
 *
 * Covers the authorization request (space-separated scopes, redirect URI) and the
 * mapping of the UserInfo claims onto the keys the login flow reads. No network call:
 * building an authorization URL is local for GenericProvider, and the Azure provider is
 * only inspected, never asked for its (remote) OpenID configuration.
 */
class OAuth2GenericProviderTest extends TestCase
{
    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function settings(array $overrides = []): array
    {
        return array_merge([
            'cpassman_url' => 'https://teampass.example.com/',
            'oauth2_client_id' => 'client-id',
            'oauth2_client_secret' => 'client-secret',
            'oauth2_tenant_id' => '',
            'oauth2_client_endpoint' => 'https://authentik.example.com/application/o/authorize/',
            'oauth2_client_token' => 'https://authentik.example.com/application/o/token/',
            'oauth2_client_urlResourceOwnerDetails' => 'https://authentik.example.com/application/o/userinfo/',
            'oauth2_client_scopes' => 'openid, profile,email,',
        ], $overrides);
    }

    private function provider(OAuth2Controller $controller): object
    {
        $property = new ReflectionProperty(OAuth2Controller::class, 'provider');
        $property->setAccessible(true);

        return $property->getValue($controller);
    }

    /**
     * @return array<string, string>
     */
    private function authorizationQuery(OAuth2Controller $controller): array
    {
        $provider = $this->provider($controller);
        $this->assertInstanceOf(GenericProvider::class, $provider);

        parse_str((string) parse_url($provider->getAuthorizationUrl(), PHP_URL_QUERY), $query);

        return $query;
    }

    public function testGenericProviderRequestsSpaceSeparatedScopes(): void
    {
        $query = $this->authorizationQuery(new OAuth2Controller($this->settings()));

        $this->assertSame('openid profile email', $query['scope']);
    }

    public function testGenericRedirectUriIgnoresTrailingSlashOfTeampassUrl(): void
    {
        $withSlash = $this->authorizationQuery(new OAuth2Controller($this->settings()));
        $withoutSlash = $this->authorizationQuery(new OAuth2Controller($this->settings([
            'cpassman_url' => 'https://teampass.example.com',
        ])));

        $this->assertSame('https://teampass.example.com/index.php?post_type=oauth2', $withSlash['redirect_uri']);
        $this->assertSame($withSlash['redirect_uri'], $withoutSlash['redirect_uri']);
    }

    public function testAuthorizationRequestSendsPromptWithoutApprovalPrompt(): void
    {
        $provider = $this->provider(new OAuth2Controller($this->settings()));
        $this->assertInstanceOf(GenericProvider::class, $provider);

        parse_str(
            (string) parse_url($provider->getAuthorizationUrl(OAuth2Controller::authorizationOptions()), PHP_URL_QUERY),
            $query
        );

        // Google answers "Conflict params: approval_prompt and prompt" when both are sent
        $this->assertSame('select_account', $query['prompt']);
        $this->assertArrayNotHasKey('approval_prompt', $query);
    }

    public function testRedirectUsesTheAuthorizationOptions(): void
    {
        $method = new ReflectionMethod(OAuth2Controller::class, 'redirect');
        $lines = file((string) $method->getFileName());
        $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString('getAuthorizationUrl(self::authorizationOptions())', $body);
    }

    public function testEntraProviderReceivesCleanScopes(): void
    {
        $provider = $this->provider(new OAuth2Controller($this->settings([
            'oauth2_client_endpoint' => 'https://login.microsoftonline.com/tenant/oauth2/v2.0/authorize',
            'oauth2_tenant_id' => '00000000-0000-0000-0000-000000000000',
        ])));

        $this->assertInstanceOf(Azure::class, $provider);
        $this->assertSame(['openid', 'profile', 'email'], $provider->scope);
    }

    public function testAuthentikDefaultClaimsAreMapped(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo([
            'sub' => '2d4e6f8a',
            'preferred_username' => 'jdoe',
            'nickname' => 'jdoe',
            'name' => 'John Doe',
            'given_name' => 'John Doe',
            'email' => 'john.doe@example.com',
            'email_verified' => false,
            'groups' => ['TeamPass Users', 'Managers'],
        ]);

        $this->assertSame('jdoe', $user['userPrincipalName']);
        $this->assertSame('John Doe', $user['givenname']);
        $this->assertSame('', $user['surname']);
        $this->assertSame('john.doe@example.com', $user['mail']);
        $this->assertSame('2d4e6f8a', $user['sub'], 'sub must be kept: the login page derives the account password from it');
        $this->assertSame([
            ['id' => 'TeamPass Users', 'displayName' => 'TeamPass Users'],
            ['id' => 'Managers', 'displayName' => 'Managers'],
        ], $user['groups']);
    }

    public function testKeycloakRolesAndGroupsAreMergedWithoutDuplicates(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo([
            'sub' => 'f3a1',
            'preferred_username' => 'alice@example.com',
            'given_name' => 'Alice',
            'family_name' => 'Martin',
            'groups' => ['Managers'],
            'realm_access' => ['roles' => ['Managers', 'offline_access']],
        ]);

        $this->assertSame('alice@example.com', $user['userPrincipalName']);
        $this->assertSame('Alice', $user['givenname']);
        $this->assertSame('Martin', $user['surname']);
        $this->assertSame([
            ['id' => 'Managers', 'displayName' => 'Managers'],
            ['id' => 'offline_access', 'displayName' => 'offline_access'],
        ], $user['groups']);
    }

    public function testGroupObjectsFromCustomMappingsAreAccepted(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo([
            'sub' => 'a1',
            'preferred_username' => 'bob',
            'realm_access' => ['roles' => [
                ['id' => 'g-1', 'displayName' => 'Managers'],
                ['name' => 'Auditors'],
            ]],
        ]);

        $this->assertSame([
            ['id' => 'g-1', 'displayName' => 'Managers'],
            ['id' => 'Auditors', 'displayName' => 'Auditors'],
        ], $user['groups']);
    }

    public function testMalformedOptionalClaimsAreIgnored(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo([
            'sub' => 'a1',
            'preferred_username' => 'bob',
            'given_name' => ['unexpected'],
            'email' => null,
            'groups' => 'Managers',
            'realm_access' => 'not-an-object',
        ]);

        $this->assertSame('', $user['givenname']);
        $this->assertSame('', $user['mail']);
        $this->assertSame([], $user['groups']);

        $user = OAuth2Controller::mapGenericUserInfo([
            'sub' => 'a1',
            'preferred_username' => 'bob',
            'groups' => [null, '', '  ', ['id' => 'no-name'], 42, 'Managers'],
        ]);

        $this->assertSame([
            ['id' => '42', 'displayName' => '42'],
            ['id' => 'Managers', 'displayName' => 'Managers'],
        ], $user['groups']);
    }

    public function testMissingSubjectIsRejected(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('"sub"');

        OAuth2Controller::mapGenericUserInfo(['preferred_username' => 'bob']);
    }

    public function testMissingUsernameIsRejected(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('"preferred_username"');

        OAuth2Controller::mapGenericUserInfo(['sub' => 'a1', 'preferred_username' => '  ']);
    }

    /**
     * UserInfo answer of Google for a Google Workspace account: no preferred_username.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function googleClaims(array $overrides = []): array
    {
        return array_merge([
            'sub' => '110248495921238986420',
            'name' => 'Jane Doe',
            'given_name' => 'Jane',
            'family_name' => 'Doe',
            'picture' => 'https://lh3.googleusercontent.com/a/x',
            'email' => 'jane.doe@example.com',
            'email_verified' => true,
            'hd' => 'example.com',
        ], $overrides);
    }

    public function testGoogleAnswerIsRejectedWithTheDefaultUsernameClaim(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('"preferred_username"');

        OAuth2Controller::mapGenericUserInfo(self::googleClaims());
    }

    public function testEmailUsernameClaimMapsAGoogleAnswer(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo(self::googleClaims(), 'email');

        $this->assertSame('jane.doe@example.com', $user['userPrincipalName']);
        $this->assertSame('Jane', $user['givenname']);
        $this->assertSame('Doe', $user['surname']);
        $this->assertSame('jane.doe@example.com', $user['mail']);
        $this->assertSame([], $user['groups']);
    }

    public function testEmailUsernameClaimIgnoresPreferredUsername(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo(
            self::googleClaims(['preferred_username' => 'admin']),
            'email'
        );

        $this->assertSame('jane.doe@example.com', $user['userPrincipalName']);
    }

    public function testMissingEmailIsRejectedWithTheEmailUsernameClaim(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('"email"');

        OAuth2Controller::mapGenericUserInfo(['sub' => 'a1', 'preferred_username' => 'bob'], 'email');
    }

    public function testUnknownUsernameClaimFallsBackToPreferredUsername(): void
    {
        foreach (['', 'sub', 'name', ' email2'] as $setting) {
            $user = OAuth2Controller::mapGenericUserInfo(
                ['sub' => 'a1', 'preferred_username' => 'bob', 'name' => 'x', 'email' => 'e@example.com'],
                $setting
            );
            $this->assertSame('bob', $user['userPrincipalName'], $setting);
        }
        $this->assertSame('email', OAuth2Controller::usernameClaim(' email '));
    }

    public function testEmailDomainsAreParsed(): void
    {
        $this->assertSame([], OAuth2Controller::parseEmailDomains(''));
        $this->assertSame([], OAuth2Controller::parseEmailDomains(' , ;'));
        $this->assertSame(
            ['example.com', 'example.org'],
            OAuth2Controller::parseEmailDomains(" Example.com,@example.org;\nexample.com ")
        );
    }

    public function testGoogleWorkspaceAccountOfAnAllowedDomainSignsIn(): void
    {
        OAuth2Controller::checkEmailDomain(self::googleClaims(), 'example.org, example.com', 'email');
        OAuth2Controller::checkEmailDomain(self::googleClaims(['email_verified' => 'true']), 'example.com', 'email');
        OAuth2Controller::checkEmailDomain(self::googleClaims(['email' => 'Jane.Doe@EXAMPLE.com', 'hd' => 'Example.COM']), 'example.com', 'email');
        $this->addToAssertionCount(3);
    }

    public function testKeycloakAnswerIsNotCheckedWithoutADomainList(): void
    {
        OAuth2Controller::checkEmailDomain(['sub' => 'a1', 'preferred_username' => 'bob'], '', 'preferred_username');
        OAuth2Controller::checkEmailDomain(['sub' => 'a1', 'preferred_username' => 'bob'], '', 'unknown');
        $this->addToAssertionCount(2);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string, 3: string}>
     */
    public static function refusedSignInProvider(): array
    {
        return [
            'email login without domain list' => [self::googleClaims(), '', 'email', 'no allowed e-mail domain'],
            'consumer Gmail account' => [self::googleClaims(['email' => 'jane.doe@gmail.com', 'hd' => null]), 'example.com', 'email', 'domain of the e-mail'],
            'consumer account, no hd claim' => [array_diff_key(self::googleClaims(['email' => 'jane.doe@gmail.com']), ['hd' => true]), 'example.com', 'email', 'domain of the e-mail'],
            'unverified e-mail' => [self::googleClaims(['email_verified' => false]), 'example.com', 'email', 'email_verified'],
            'unverified e-mail as text' => [self::googleClaims(['email_verified' => 'false']), 'example.com', 'email', 'email_verified'],
            'no email_verified claim' => [array_diff_key(self::googleClaims(), ['email_verified' => true]), 'example.com', 'email', 'email_verified'],
            'email_verified as number' => [self::googleClaims(['email_verified' => 1]), 'example.com', 'email', 'email_verified'],
            'subdomain is not the domain' => [self::googleClaims(['email' => 'jane@mail.example.com']), 'example.com', 'email', 'domain of the e-mail'],
            'suffix is not the domain' => [self::googleClaims(['email' => 'jane@evilexample.com']), 'example.com', 'email', 'domain of the e-mail'],
            'two @, last one counts' => [self::googleClaims(['email' => 'jane@example.com@gmail.com']), 'example.com', 'email', 'domain of the e-mail'],
            'no local part' => [self::googleClaims(['email' => '@example.com']), 'example.com', 'email', 'domain of the e-mail'],
            'missing e-mail' => [array_diff_key(self::googleClaims(), ['email' => true]), 'example.com', 'email', 'domain of the e-mail'],
            'other hosted domain' => [self::googleClaims(['hd' => 'other.example']), 'example.com', 'email', '"hd"'],
            'hosted domain not a string' => [self::googleClaims(['hd' => ['example.com']]), 'example.com', 'email', '"hd"'],
            'preferred_username login, other domain' => [self::googleClaims(['preferred_username' => 'jane', 'email' => 'jane@other.example', 'hd' => null]), 'example.com', 'preferred_username', 'domain of the e-mail'],
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedSignInProvider')]
    public function testSignInIsRefused(array $claims, string $domains, string $usernameClaim, string $message): void
    {
        $claims = array_filter($claims, static fn($value): bool => $value !== null);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($message);

        OAuth2Controller::checkEmailDomain($claims, $domains, $usernameClaim);
    }

    public function testCallbackChecksTheDomainsOfGenericProviders(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/includes/libraries/teampassclasses/oauth2controller/src/OAuth2Controller.php');
        $start = strpos($source, 'public function callback()');
        $this->assertNotFalse($start);
        $callback = substr($source, $start, (int) strpos($source, 'private function entraUserGroups', $start) - $start);

        $this->assertStringContainsString('$user = self::mapGenericUserInfo($claims, $usernameClaim);', $callback);
        $this->assertStringContainsString("(string) (\$this->settings['oauth2_allowed_email_domains'] ?? ''),", $callback);
        $this->assertLessThan(
            strpos($callback, '$identity = self::genericIdentity('),
            strpos($callback, '$refusal = self::emailDomainRefusal(')
        );
        $this->assertStringContainsString("'refusal' => \$refusal,", $callback);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string, 3: string}>
     */
    public static function refusalReasonProvider(): array
    {
        return [
            'allowed Workspace account' => [self::googleClaims(), 'example.com', 'email', ''],
            'no domain list, preferred_username login' => [self::googleClaims(), '', 'preferred_username', ''],
            'no domain list, email login' => [self::googleClaims(), '', 'email', 'oauth2_refused_no_allowed_domain'],
            'unverified e-mail' => [self::googleClaims(['email_verified' => false]), 'example.com', 'email', 'oauth2_refused_email_not_verified'],
            'consumer Gmail account' => [self::googleClaims(['email' => 'jane.doe@gmail.com']), 'example.com', 'email', 'oauth2_refused_email_domain'],
            'other hosted domain' => [self::googleClaims(['hd' => 'other.example']), 'example.com', 'email', 'oauth2_refused_hosted_domain'],
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusalReasonProvider')]
    public function testRefusalReasonIsReported(array $claims, string $domains, string $usernameClaim, string $reason): void
    {
        $this->assertSame($reason, OAuth2Controller::emailDomainRefusal($claims, $domains, $usernameClaim));
    }

    public function testEveryRefusalReasonIsTranslated(): void
    {
        $english = require __DIR__ . '/../../app/includes/language/english.php';
        $french = require __DIR__ . '/../../app/includes/language/french.php';

        foreach (array_keys(OAuth2Controller::EMAIL_REFUSAL_MESSAGES) as $reason) {
            // The reason is the label of the failed_auth entry, translated on the activity page
            $this->assertArrayHasKey($reason, $english);
            $this->assertArrayHasKey($reason, $french);
        }
    }

    public function testLoginPageLogsTheRefusedSignIns(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/core/login.php');

        $this->assertStringContainsString("if (isset(\$userInfo['refusal']) === true) {", $source);
        $this->assertStringContainsString("preg_replace('/[^\\P{C}]|\"/u', '', (string) \$userInfo['refusedEmail'])", $source);
        $this->assertStringContainsString(
            "logEvents(\$SETTINGS, 'failed_auth', (string) \$userInfo['refusal'], '', \$refusedEmail, \$refusedEmail);",
            $source
        );
    }

    /**
     * Build an unsigned JWT carrying the given claims (the signature part is never read).
     *
     * @param array<string, mixed> $claims
     */
    private function idToken(array $claims): string
    {
        $encode = static fn (string $part): string => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');

        return $encode('{"alg":"RS256"}') . '.' . $encode((string) json_encode($claims)) . '.signature';
    }

    public function testEntraIdentityIsTheLowercasedObjectIdUnderAFixedIssuer(): void
    {
        $identity = OAuth2Controller::entraIdentity([
            'id' => '0F8E1C2A-5B6D-4E7F-8A9B-0C1D2E3F4A5B',
            'userPrincipalName' => 'jdoe@a.example',
        ]);

        // Never the tenant: oauth2_tenant_id holds a GUID or a domain, so it is no stable key
        $this->assertSame('entra', $identity['identityIssuer']);
        $this->assertSame('0f8e1c2a-5b6d-4e7f-8a9b-0c1d2e3f4a5b', $identity['identitySubject']);
    }

    public function testEntraAnswerWithoutObjectIdGivesNoSubject(): void
    {
        $this->assertSame('', OAuth2Controller::entraIdentity(['userPrincipalName' => 'jdoe@a.example'])['identitySubject']);
    }

    public function testGenericIdentityUsesTheIssuerOfTheIdToken(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo(['sub' => 'Ab12', 'preferred_username' => 'jdoe']);
        $identity = OAuth2Controller::genericIdentity(
            ['id_token' => $this->idToken(['iss' => 'https://authentik.example.com/application/o/teampass/', 'sub' => 'Ab12'])],
            $user,
            'https://authentik.example.com/application/o/authorize/'
        );

        $this->assertSame('https://authentik.example.com/application/o/teampass/', $identity['identityIssuer']);
        // sub is case-sensitive (OpenID Connect Core §2): kept as is
        $this->assertSame('Ab12', $identity['identitySubject']);
    }

    public function testGenericIdentityFallsBackToTheAuthorizationOrigin(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo(['id' => 1234, 'preferred_username' => 'jdoe']);

        $withoutToken = OAuth2Controller::genericIdentity([], $user, 'HTTPS://SSO.Example.com:8443/oauth/authorize?x=1');
        $this->assertSame('https://sso.example.com:8443', $withoutToken['identityIssuer']);
        $this->assertSame('1234', $withoutToken['identitySubject']);

        $notAJwt = OAuth2Controller::genericIdentity(['id_token' => 'opaque'], $user, 'https://sso.example.com/authorize');
        $this->assertSame('https://sso.example.com', $notAJwt['identityIssuer']);
    }

    public function testGenericIdentityRefusesAUserInfoSubjectThatDiffersFromTheIdToken(): void
    {
        $user = OAuth2Controller::mapGenericUserInfo(['sub' => 'attacker', 'preferred_username' => 'jdoe']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('"sub"');

        OAuth2Controller::genericIdentity(
            ['id_token' => $this->idToken(['iss' => 'https://idp.example.com', 'sub' => 'victim'])],
            $user,
            'https://idp.example.com/authorize'
        );
    }
}
