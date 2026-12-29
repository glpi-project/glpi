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

namespace Glpi\Tests\CollabSpike;

use KnowbaseItem;
use RuntimeException;

/**
 * P0.3 spike: model of one browser tab.
 *
 * The shared document is modelled as a set of contribution identifiers: applying an update
 * adds its identifiers, twice or in any order with the same result. This is the property of
 * the real shared document that matters here (shown on the real editor in P0.2). The HTML
 * sent on save lists every identifier the tab holds, so the tests can tell exactly which
 * contributions a saved article contains.
 */
final class Client
{
    /** @var array<string, true> Contributions held by this tab. */
    public array $doc = [];
    /** @var array<string, ?int> Own contributions and the sequence they were stored at, if known. */
    public array $own = [];
    /** @var array<string, true> Own contributions known to be in a saved article. */
    public array $saved = [];
    public int $acked = -1;
    public int $base_content_version = 0;
    public string $name = '';
    public ?string $illustration = null;
    public string $form_version = '';
    public array $token = [];
    public string $state = 'new';
    /** @var list<array> Every answer received, for the tests. */
    public array $log = [];

    private int $counter = 0;

    public function __construct(
        public readonly Relay $relay,
        public readonly int $article_id,
        public readonly int $user,
        public readonly string $tab,
    ) {}

    public static function encode(array $ids): string
    {
        return json_encode(array_values($ids));
    }

    public static function html(array $ids): string
    {
        sort($ids);
        return '<p>' . implode(' ', $ids) . '</p>';
    }

    /** @return list<string> */
    public static function idsOf(?string $html): array
    {
        return preg_split('/\s+/', trim(strip_tags((string) $html)), -1, PREG_SPLIT_NO_EMPTY);
    }

    /** Join, then seed from the saved article if the generation is empty, then catch up. */
    public function join(): array
    {
        $answer = $this->relay->join($this->article_id, $this->user, $this->tab);
        $this->token = $answer['token'];
        $this->doc = [];
        $this->acked = -1;
        $this->state = 'joined';
        $this->loadForm();

        if ($answer['last_sequence'] === -1) {
            $article = new KnowbaseItem();
            $article->getFromDB($this->article_id);
            $seed = $this->relay->seed(
                $this->token,
                $this->relay->contentVersion($this->article_id),
                self::encode(self::idsOf($article->fields['answer']))
            );
            $this->log[] = $seed;
        }
        $this->pull();
        return $answer;
    }

    public function loadForm(): void
    {
        $article = new KnowbaseItem();
        $article->getFromDB($this->article_id);
        $this->name = $article->fields['name'];
        $this->illustration = $article->fields['illustration'];
        $this->form_version = Relay::formVersion($this->name, $this->illustration);
    }

    /** Types something: a new contribution, held locally. */
    public function edit(): string
    {
        $id = "u{$this->user}{$this->tab}n" . (++$this->counter);
        $this->doc[$id] = true;
        $this->own[$id] = null;
        return $id;
    }

    /** Own contributions not known to be stored. */
    public function unsent(): array
    {
        return array_keys(array_filter($this->own, static fn(?int $sequence): bool => $sequence === null));
    }

    public function push(): array
    {
        $ids = $this->unsent();
        $answer = $this->relay->push($this->token, self::encode($ids));
        $this->log[] = $answer;
        if ($answer['ok']) {
            foreach ($ids as $id) {
                $this->own[$id] = $answer['sequence'];
            }
        } else {
            $this->react($answer);
        }
        return $answer;
    }

    public function pull(): array
    {
        $answer = $this->relay->pull($this->token, $this->acked);
        $this->log[] = ['ok' => $answer['ok'], 'code' => $answer['code'] ?? null];
        if (!$answer['ok']) {
            $this->react($answer);
            return $answer;
        }
        foreach ($answer['envelopes'] as $envelope) {
            if ($envelope['sequence'] !== $this->acked + 1) {
                throw new RuntimeException("Gap: got {$envelope['sequence']} after {$this->acked}");
            }
            if ($envelope['kind'] === 'control') {
                if ($envelope['meta']['kind'] === 'revision_saved') {
                    $result = $envelope['meta']['result'];
                    $this->base_content_version = $result['content_version'];
                    foreach ($this->own as $id => $sequence) {
                        // D58: an edit whose sequence is unknown stays unsaved.
                        if ($sequence !== null && $sequence <= $result['saved_through']) {
                            $this->saved[$id] = true;
                        }
                    }
                } elseif ($envelope['meta']['kind'] === 'room_restarting') {
                    $this->state = 'restarting';
                }
            } else {
                foreach (json_decode($envelope['payload'], true) as $id) {
                    $this->doc[$id] = true;
                }
                if ($envelope['kind'] === 'seed') {
                    $this->base_content_version = $envelope['meta']['content_version'];
                }
            }
            $this->acked = $envelope['sequence'];
        }
        return $answer;
    }

    /** The synchronous capture made by the browser before a Save. */
    public function capture(array $overrides = []): array
    {
        $b = $this->acked;
        $pending = array_keys(array_filter(
            $this->own,
            static fn(?int $sequence): bool => $sequence === null || $sequence > $b
        ));
        return $overrides + [
            'html' => self::html(array_keys($this->doc)),
            'name' => $this->name,
            'illustration' => $this->illustration,
            'b' => $b,
            'p' => $pending === [] ? '' : self::encode($pending),
            'base_content_version' => $this->base_content_version,
            'form_version' => $this->form_version,
            'save_key' => bin2hex(random_bytes(8)),
        ];
    }

    /** Sends a captured Save, without any retry. */
    public function send(array $request): array
    {
        $answer = $this->relay->save($this->token, $request);
        $this->log[] = $answer;
        if ($answer['ok']) {
            // The saver's own edits were in the HTML it sent.
            foreach (self::idsOf($request['html']) as $id) {
                if (array_key_exists($id, $this->own)) {
                    $this->saved[$id] = true;
                }
            }
            $this->form_version = Relay::formVersion($request['name'], $request['illustration']);
        } else {
            $this->react($answer);
        }
        return $answer;
    }

    public function saveOnce(array $overrides = []): array
    {
        return $this->send($this->capture($overrides));
    }

    /** Save as the browser does: catch up and capture again on STALE_SEQUENCE, rebase the form on STALE_FORM. */
    public function save(array $overrides = [], int $attempts = 20): array
    {
        $answer = ['ok' => false, 'code' => 'NOT_TRIED'];
        for ($i = 0; $i < $attempts; $i++) {
            $answer = $this->saveOnce($overrides);
            if ($answer['ok']) {
                return $answer;
            }
            if ($answer['code'] === 'STALE_SEQUENCE') {
                $this->pull();
            } elseif ($answer['code'] === 'STALE_FORM') {
                // D6: fields the saver did not touch adopt the current value.
                $this->name = $answer['current']['name'];
                $this->illustration = $answer['current']['illustration'];
                $this->form_version = Relay::formVersion($this->name, $this->illustration);
                unset($overrides['name'], $overrides['illustration']);
            } elseif ($answer['code'] === 'ROOM_RESTARTING' && $answer['retry']) {
                usleep(50_000);
                $this->pull();
            } else {
                return $answer;
            }
        }
        return $answer;
    }

    /** Own contributions this tab must still report as unsaved. */
    public function unsaved(): array
    {
        return array_values(array_diff(array_keys($this->own), array_keys($this->saved)));
    }

    private function react(array $answer): void
    {
        $this->state = match ($answer['code']) {
            'GENERATION_CHANGED' => 'reset_required',
            'ROOM_SIZE_LIMIT', 'ROOM_RESTARTING' => 'read_only',
            default => $this->state,
        };
    }
}
