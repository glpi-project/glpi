<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace tests\units\Glpi\Knowbase;

use Entity_KnowbaseItem;
use Glpi\Security\SessionTracker;
use Glpi\Tests\CollabSpike\SecurityContext;
use Glpi\Tests\CollabSpike\Token;
use Glpi\Tests\DbTestCase;
use GLPIKey;
use KnowbaseItem;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use Profile_User;
use ProfileRight;
use Session;
use User;

/**
 * P0.4 spike: collaboration token and rights recheck without a PHP session.
 */
final class CollabSpikeAuthTest extends DbTestCase
{
    private const EXPECTED = ['protocol' => 1, 'article' => 7, 'language' => '', 'room' => 3, 'tab' => 'tab-a'];
    private const CLAIMS = [
        'v' => 1, 'uid' => 2, 'pid' => 4, 'eid' => 0, 'rec' => true, 'all' => false, 'sid' => 'abc',
        'art' => 7, 'lang' => '', 'room' => 3, 'gen' => 1, 'tab' => 'tab-a', 'scope' => 'edit',
    ];

    private function token(): Token
    {
        return new Token(Token::deriveKey(str_repeat('k', 32)));
    }

    private static function forge(array $claims, string $key, string $algorithm = 'sha256'): string
    {
        $encode = static fn(string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $body = $encode(json_encode($claims));
        return $body . '.' . $encode(hash_hmac($algorithm, $body, $key, true));
    }

    public function testAValidTokenGivesBackItsClaims(): void
    {
        $token = $this->token()->issue(self::CLAIMS, 1000);
        $answer = $this->token()->validate($token, self::EXPECTED, 1060);
        $this->assertTrue($answer['ok']);
        $this->assertSame(2, $answer['claims']['uid']);
        $this->assertSame(1120, $answer['claims']['exp']);
        $this->assertLessThan(600, strlen($token), 'Fits easily in a header');
        // Two tokens of the same tab differ, and no secret is readable in them.
        $this->assertNotSame($token, $this->token()->issue(self::CLAIMS, 1000));
        $this->assertStringNotContainsString(str_repeat('k', 8), base64_decode(strtr(explode('.', $token)[0], '-_', '+/')));
    }

    public static function otherRooms(): iterable
    {
        yield 'another article' => [['article' => 8], 'TOKEN_INVALID'];
        yield 'another language' => [['language' => 'fr_FR'], 'TOKEN_INVALID'];
        yield 'another room' => [['room' => 4], 'TOKEN_INVALID'];
        yield 'another tab' => [['tab' => 'tab-b'], 'TOKEN_INVALID'];
        yield 'another protocol version' => [['protocol' => 2], 'PROTOCOL_MISMATCH'];
    }

    #[DataProvider('otherRooms')]
    public function testATokenIsRefusedAnywhereElse(array $difference, string $code): void
    {
        $token = $this->token()->issue(self::CLAIMS, 1000);
        $this->assertSame(['ok' => false, 'code' => $code], $this->token()->validate($token, $difference + self::EXPECTED, 1001));
    }

    public function testExpiryAndClockLeeway(): void
    {
        $token = $this->token()->issue(self::CLAIMS, 1000);
        $validate = fn(float $now): array => $this->token()->validate($token, self::EXPECTED, $now);
        $this->assertTrue($validate(1119)['ok']);
        // Ten seconds of tolerance for a relay whose clock is late.
        $this->assertTrue($validate(1129)['ok']);
        $this->assertSame('TOKEN_EXPIRED', $validate(1130)['code']);
        $this->assertSame('TOKEN_EXPIRED', $validate(5000)['code']);
        // And for a relay whose clock is early.
        $this->assertTrue($validate(991)['ok']);
        $this->assertSame('TOKEN_INVALID', $validate(989)['code']);
        // A tab renewing at half-life always holds a token with at least 50 seconds left.
        $this->assertGreaterThanOrEqual(50, 1120 + Token::LEEWAY - (1060 + Token::LEEWAY + 10));
    }

    public static function alteredTokens(): iterable
    {
        $key = Token::deriveKey(str_repeat('k', 32));
        $good = (new Token($key))->issue(self::CLAIMS, 1000);
        [$body, $signature] = explode('.', $good);
        $claims = self::CLAIMS + ['pur' => Token::PURPOSE, 'iat' => 1000, 'exp' => 1120, 'jti' => 'x'];

        yield 'empty' => [''];
        yield 'no signature' => [$body];
        yield 'empty signature' => [$body . '.'];
        yield 'signature of another token' => [explode('.', (new Token($key))->issue(['uid' => 3] + self::CLAIMS, 1000))[0] . '.' . $signature];
        yield 'one character of the claims changed' => [substr_replace($body, $body[10] === 'A' ? 'B' : 'A', 10, 1) . '.' . $signature];
        yield 'one character of the signature changed' => [$body . '.' . substr_replace($signature, $signature[5] === 'A' ? 'B' : 'A', 5, 1)];
        yield 'truncated signature' => [$body . '.' . substr($signature, 0, 20)];
        yield 'text added after the token' => [$good . 'AAAA'];
        yield 'third part added' => [$good . '.' . $signature];
        yield 'padding added' => [$body . '=.' . $signature];
        yield 'signed with the GLPI key itself' => [self::forge($claims, str_repeat('k', 32))];
        yield 'signed with another key' => [self::forge($claims, Token::deriveKey(str_repeat('z', 32)))];
        yield 'signed with an empty key' => [self::forge($claims, '')];
        yield 'signed with another algorithm' => [self::forge($claims, $key, 'sha512')];
        yield 'wrong purpose' => [self::forge(['pur' => 'oauth'] + $claims, $key)];
        yield 'no purpose' => [self::forge(array_diff_key($claims, ['pur' => 1]), $key)];
        yield 'user as text' => [self::forge(['uid' => '2'] + $claims, $key)];
        yield 'expiry as text' => [self::forge(['exp' => '99999999999'] + $claims, $key)];
        yield 'no expiry' => [self::forge(array_diff_key($claims, ['exp' => 1]), $key)];
        yield 'claims are not an object' => [self::forge([], $key)];
        yield 'oversized' => [self::forge(['pad' => str_repeat('a', 3000)] + $claims, $key)];
    }

    #[DataProvider('alteredTokens')]
    public function testAlteredTokensAreRefused(string $token): void
    {
        $this->assertSame(['ok' => false, 'code' => 'TOKEN_INVALID'], $this->token()->validate($token, self::EXPECTED, 1001));
    }

    public function testAKeyChangeInvalidatesEveryToken(): void
    {
        $before = new Token(Token::deriveKey(random_bytes(32)));
        $after = new Token(Token::deriveKey(random_bytes(32)));
        $token = $before->issue(self::CLAIMS, 1000);
        $this->assertTrue($before->validate($token, self::EXPECTED, 1001)['ok']);
        // The client receives TOKEN_INVALID, joins again and gets a token signed with the new key.
        $this->assertSame('TOKEN_INVALID', $after->validate($token, self::EXPECTED, 1001)['code']);
        $this->assertTrue($after->validate($after->issue(self::CLAIMS, 1001), self::EXPECTED, 1002)['ok']);
    }

    public function testTheRelayKeyFileNeverHoldsTheGlpiKey(): void
    {
        $glpi_key = (new GLPIKey())->get();
        $path = GLPI_TMP_DIR . '/collab-spike-relay.key';
        Token::writeKeyFile($path);
        try {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
            $content = file_get_contents($path);
            $this->assertSame(32, strlen($content));
            $this->assertNotSame($glpi_key, $content);
            $this->assertStringNotContainsString(substr($glpi_key, 0, 8), $content);
            // GLPI issues, the relay validates with the file only.
            $token = Token::fromGlpiKey()->issue(self::CLAIMS, 1000);
            $this->assertTrue(Token::fromKeyFile($path)->validate($token, self::EXPECTED, 1001)['ok']);
            // The file is useless for anything else: a different label gives a different key.
            $this->assertNotSame($content, hash_hkdf('sha256', $glpi_key, 32, 'something-else'));
        } finally {
            unlink($path);
        }
    }

    /**
     * An editor with its own profile, and an article of someone else visible in the root entity.
     *
     * @return array{claims: array, article: int, user: User, profile: int, link: int}
     */
    private function editor(): array
    {
        $this->login();
        $profile = $this->createItem(Profile::class, ['name' => 'Collab spike editor', 'interface' => 'central']);
        $this->setKnowbaseRights($profile->getID(), READ | UPDATE);
        $other = $this->createItem(Profile::class, ['name' => 'Collab spike reader', 'interface' => 'central']);
        $this->setKnowbaseRights($other->getID(), READ);
        $user = $this->createItem(User::class, ['name' => 'collab_spike_user', 'profiles_id' => $other->getID(), 'entities_id' => 0], ['profiles_id']);
        $link = $this->createItem(Profile_User::class, ['users_id' => $user->getID(), 'profiles_id' => $profile->getID(), 'entities_id' => 0, 'is_recursive' => 1]);
        $this->createItem(Profile_User::class, ['users_id' => $user->getID(), 'profiles_id' => $other->getID(), 'entities_id' => 0, 'is_recursive' => 1]);

        $article = $this->createItem(KnowbaseItem::class, ['name' => 'Collab spike rights', 'answer' => '<p>text</p>']);
        $this->createItem(Entity_KnowbaseItem::class, ['knowbaseitems_id' => $article->getID(), 'entities_id' => 0, 'is_recursive' => 1]);

        // The editor logs in normally and switches to the editing profile: this is the Join.
        $this->login('collab_spike_user');
        Session::changeProfile($profile->getID());
        $this->assertTrue(SecurityContext::canEdit($article->getID()), 'The editor can edit in a normal session');
        $claims = SecurityContext::claimsOfCurrentSession();
        $this->assertSame($profile->getID(), $claims['pid']);
        $this->assertIsString($claims['sid']);

        return ['claims' => $claims, 'article' => $article->getID(), 'user' => $user, 'profile' => $profile->getID(), 'link' => $link->getID(), 'reader' => $other->getID()];
    }

    private function setKnowbaseRights(int $profile_id, int $rights): void
    {
        global $DB;
        $DB->updateOrInsert(ProfileRight::getTable(), ['rights' => $rights], ['profiles_id' => $profile_id, 'name' => 'knowbase']);
        $DB->update(Profile::getTable(), ['last_rights_update' => date('Y-m-d H:i:s')], ['id' => $profile_id]);
    }

    /** One stateless request: nothing is known but the claims of the token. */
    private function request(array $claims, int $article_id): array
    {
        $_SESSION = [];
        $status = session_status();
        $id = session_id();
        $context = SecurityContext::enter($claims);
        $this->assertSame($status, session_status(), 'No PHP session is opened');
        $this->assertSame($id, session_id());
        if (!$context['ok']) {
            return $context;
        }
        return SecurityContext::canEdit($article_id) ? ['ok' => true] : ['ok' => false, 'code' => 'FORBIDDEN', 'reason' => 'no update right on the article'];
    }

    public function testTheContextIsRebuiltWithoutASession(): void
    {
        $editor = $this->editor();
        $answer = $this->request($editor['claims'], $editor['article']);
        $this->assertSame(['ok' => true], $answer);
        $this->assertSame($editor['user']->getID(), Session::getLoginUserID());
        $this->assertSame($editor['profile'], $_SESSION['glpiactiveprofile']['id']);
        // The profile of the token is used, not the user's default one, which cannot edit.
        $this->assertNotSame($editor['profile'], $editor['user']->fields['profiles_id']);
        $reader = $this->request(['pid' => $editor['reader']] + $editor['claims'], $editor['article']);
        $this->assertSame('no update right on the article', $reader['reason']);
    }

    public static function revocations(): iterable
    {
        global $DB;
        yield 'update right removed from the profile' => [
            fn(self $test, array $editor) => $test->setKnowbaseRights($editor['profile'], READ),
            'no update right on the article',
        ];
        yield 'profile removed from the user' => [
            fn(self $test, array $editor) => (new Profile_User())->delete(['id' => $editor['link']], true),
            'profile no longer assigned',
        ];
        yield 'profile deleted' => [
            fn(self $test, array $editor) => (new Profile())->delete(['id' => $editor['profile']], true),
            'profile no longer assigned',
        ];
        yield 'authorization moved to another entity' => [
            function (self $test, array $editor) {
                $entity = $test->createItem(\Entity::class, ['name' => 'Collab spike elsewhere', 'entities_id' => 0]);
                (new Profile_User())->update(['id' => $editor['link'], 'entities_id' => $entity->getID()]);
            },
            'entity no longer allowed',
        ];
        yield 'user disabled' => [
            fn(self $test, array $editor) => $editor['user']->update(['id' => $editor['user']->getID(), 'is_active' => 0]),
            'user disabled or deleted',
        ];
        yield 'user put in the trash' => [
            fn(self $test, array $editor) => $editor['user']->delete(['id' => $editor['user']->getID()]),
            'user disabled or deleted',
        ];
        yield 'user deleted for good' => [
            fn(self $test, array $editor) => $editor['user']->delete(['id' => $editor['user']->getID()], true),
            null,
        ];
        yield 'account validity ended' => [
            fn(self $test, array $editor) => $editor['user']->update(['id' => $editor['user']->getID(), 'end_date' => '2020-01-01 00:00:00']),
            'user disabled or deleted',
        ];
        yield 'article no longer visible to the user' => [
            fn(self $test, array $editor) => $DB->delete(Entity_KnowbaseItem::getTable(), ['knowbaseitems_id' => $editor['article']]),
            'no update right on the article',
        ];
        yield 'article deleted' => [
            fn(self $test, array $editor) => (new KnowbaseItem())->delete(['id' => $editor['article']], true),
            'no update right on the article',
        ];
        yield 'logout' => [
            fn(self $test, array $editor) => $DB->delete('glpi_users_sessions', ['login_session_uid' => $editor['claims']['sid']]),
            'login session ended',
        ];
        yield 'every session of the user revoked by an administrator' => [
            fn(self $test, array $editor) => $DB->delete('glpi_users_sessions', ['users_id' => $editor['user']->getID()]),
            'login session ended',
        ];
    }

    #[DataProvider('revocations')]
    public function testEveryRemovalIsEffectiveOnTheNextRequest(callable $remove, ?string $reason): void
    {
        $editor = $this->editor();
        $this->assertSame(['ok' => true], $this->request($editor['claims'], $editor['article']));

        // An administrator acts from another session.
        $this->login();
        $remove($this, $editor);

        $answer = $this->request($editor['claims'], $editor['article']);
        $this->assertFalse($answer['ok']);
        $this->assertSame('FORBIDDEN', $answer['code']);
        if ($reason !== null) {
            $this->assertSame($reason, $answer['reason']);
        }
        if ($answer['reason'] !== 'no update right on the article') {
            // The user itself is refused: nothing of it stays in the request.
            $this->assertFalse(Session::getLoginUserID());
        }
    }

    public function testATokenWithoutLoginSessionIsRefused(): void
    {
        $editor = $this->editor();
        $this->assertFalse($this->request(['sid' => null] + $editor['claims'], $editor['article'])['ok']);
        $this->assertFalse($this->request(['sid' => 'unknown'] + $editor['claims'], $editor['article'])['ok']);
        $this->assertTrue(SessionTracker::isSessionValid($editor['claims']['sid']));
    }

    public function testCostOfOneRecheck(): void
    {
        $editor = $this->editor();
        $this->request($editor['claims'], $editor['article']);

        $token = Token::fromGlpiKey();
        $signed = $token->issue(self::CLAIMS, 1000);
        $start = hrtime(true);
        for ($i = 0; $i < 1000; $i++) {
            $token->validate($signed, self::EXPECTED, 1001);
        }
        $validate_us = (hrtime(true) - $start) / 1e6;

        $times = [];
        for ($i = 0; $i < 100; $i++) {
            $_SESSION = [];
            $start = hrtime(true);
            SecurityContext::enter($editor['claims']);
            SecurityContext::canEdit($editor['article']);
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);
        fwrite(STDERR, "\nAUTHCOST " . json_encode([
            'token_validation_microseconds' => round($validate_us, 1),
            'rights_recheck_ms_median' => round($times[50], 2),
            'rights_recheck_ms_p95' => round($times[95], 2),
        ]) . "\n");
        $this->assertLessThan(100, $times[50]);
    }
}
