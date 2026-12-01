<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;
use InvalidArgumentException;
use PDO;

/**
 * Layered pronunciation overrides, applied to text before it is sent to Kokoro.
 * Precedence, lowest to highest: default < voice < ruleset < project.
 */
final class PronunciationService
{
    public const LAYER_LABELS = ['default' => 'Default', 'voice' => 'Voice', 'set' => 'Ruleset', 'project' => 'Project'];

    /** Bundled lists the UI can import as a ruleset (file name => set name). */
    public const BUNDLED = ['sisko-original.json' => 'Star Trek DS9: Sisko (original list)'];

    // ----- rules -----

    /** @return array<int,array<string,mixed>> */
    public function rules(string $scope, string $ref = ''): array
    {
        $this->assertLayer($scope, $ref);
        $s = $this->db()->prepare('SELECT * FROM pronunciation_rules WHERE scope=:s AND scope_ref=:r ORDER BY pattern COLLATE NOCASE');
        $s->execute(['s' => $scope, 'r' => $ref]);
        return self::order($s->fetchAll());
    }

    /**
     * The order rules are tried in, which decides between two rules that match at the same place.
     * Arranged rules (position above 0) come first, a higher layer's before a lower one's, in their saved order. The rest
     * follow as before: plain-text rules longest first, then pattern rules.
     * @param list<array<string,mixed>> $rules
     * @return list<array<string,mixed>>
     */
    public static function order(array $rules): array
    {
        $rules = array_values($rules);
        usort($rules, static function (array $a, array $b): int {
            // a rule being tried in the sound test comes first: hearing it is the point of trying it
            $ta = ($a['layer'] ?? '') === 'temp';
            $tb = ($b['layer'] ?? '') === 'temp';
            if ($ta !== $tb) return $ta ? -1 : 1;
            $pa = (int) ($a['position'] ?? 0);
            $pb = (int) ($b['position'] ?? 0);
            if (($pa > 0) !== ($pb > 0)) return $pa > 0 ? -1 : 1;
            if ($pa > 0) return [(int) ($b['rank'] ?? 0), $pa, (int) ($a['id'] ?? 0)] <=> [(int) ($a['rank'] ?? 0), $pb, (int) ($b['id'] ?? 0)];
            $ra = self::typeOf($a) === 'regex';
            $rb = self::typeOf($b) === 'regex';
            if ($ra !== $rb) return $ra ? 1 : -1;
            if (!$ra) return mb_strlen((string) $b['pattern']) <=> mb_strlen((string) $a['pattern']);
            return [(int) ($b['rank'] ?? 0), (int) ($b['id'] ?? 0)] <=> [(int) ($a['rank'] ?? 0), (int) ($a['id'] ?? 0)];
        });
        return $rules;
    }

    /** Moves a rule within its layer: "up", "down" or "top". The layer's order is saved as it is tried, so the move is exact. */
    public function move(int $ruleId, string $how): void
    {
        $s = $this->db()->prepare('SELECT scope, scope_ref FROM pronunciation_rules WHERE id=:id');
        $s->execute(['id' => $ruleId]);
        $row = $s->fetch();
        if (!$row) throw new InvalidArgumentException('That rule no longer exists.');
        $list = $this->rules((string) $row['scope'], (string) $row['scope_ref']);
        $at = null;
        foreach ($list as $i => $r) if ((int) $r['id'] === $ruleId) $at = $i;
        if ($at === null) return;
        $to = match ($how) { 'up' => max(0, $at - 1), 'down' => min(count($list) - 1, $at + 1), 'top' => 0, 'bottom' => count($list) - 1, default => throw new InvalidArgumentException('Unknown move.') };
        if ($to === $at && (int) $list[$at]['position'] > 0) return;
        $moved = array_splice($list, $at, 1);
        array_splice($list, $to, 0, $moved);
        $db = $this->db();
        $db->beginTransaction();
        $u = $db->prepare('UPDATE pronunciation_rules SET position=:p WHERE id=:id');
        foreach ($list as $i => $r) $u->execute(['p' => $i + 1, 'id' => (int) $r['id']]);
        $db->commit();
    }

    /**
     * Saves a layer's order as given (drag and drop). Ids that are not this layer's are ignored, and any of its rules
     * left out keep their place after the given ones, so a stale page cannot lose a rule.
     * @param list<int> $ids
     */
    public function reorder(string $scope, string $ref, array $ids): void
    {
        $list = $this->rules($scope, $ref);
        $byId = [];
        foreach ($list as $r) $byId[(int) $r['id']] = $r;
        $ordered = [];
        foreach ($ids as $id) if (isset($byId[(int) $id]) && !isset($ordered[(int) $id])) $ordered[(int) $id] = true;
        foreach ($list as $r) $ordered[(int) $r['id']] ??= true;
        $db = $this->db();
        $db->beginTransaction();
        $u = $db->prepare('UPDATE pronunciation_rules SET position=:p WHERE id=:id');
        $i = 0;
        foreach (array_keys($ordered) as $id) $u->execute(['p' => ++$i, 'id' => $id]);
        $db->commit();
    }

    /** Forgets the arranged order of a layer: rules go back to plain text longest first, then patterns. */
    public function resetOrder(string $scope, string $ref = ''): void
    {
        $this->assertLayer($scope, $ref);
        $this->db()->prepare('UPDATE pronunciation_rules SET position=0 WHERE scope=:s AND scope_ref=:r')->execute(['s' => $scope, 'r' => $ref]);
    }

    /** Adds a rule, or replaces the spoken form of an existing rule with the same pattern in that layer. */
    public function save(string $scope, string $ref, string $pattern, string $replacement, bool $caseSensitive = false, bool $wholeWord = true, string $note = '', ?string $matchType = null, ?int $editId = null): void
    {
        $this->assertLayer($scope, $ref);
        $matchType ??= $wholeWord ? 'word' : 'anywhere';
        if (!in_array($matchType, self::MATCH_TYPES, true)) throw new InvalidArgumentException('Unknown match type.');
        $isRegex = $matchType === 'regex';
        $pattern = $isRegex ? trim($pattern) : trim($pattern);
        $replacement = trim($replacement);
        if ($pattern === '' || mb_strlen($pattern) > ($isRegex ? 400 : 100)) throw new InvalidArgumentException($isRegex ? 'A pattern must be 1 to 400 characters.' : 'The written form must be 1 to 100 characters.');
        if ($isRegex && ($problem = self::validateRegex($pattern, $caseSensitive)) !== null) throw new InvalidArgumentException($problem);
        // An empty spoken form is allowed: it removes the text from the narration (watermarks, page markers).
        if (mb_strlen($replacement) > 200) throw new InvalidArgumentException('The spoken form is limited to 200 characters.');
        if (mb_strlen($note) > 300) throw new InvalidArgumentException('The note is limited to 300 characters.');
        if ($editId !== null) {
            // Editing a rule in place keeps its place in the order and whether it is switched on; the written form may change too.
            $stored = $isRegex ? $pattern : $this->normalize($pattern);
            $clash = $this->db()->prepare('SELECT id FROM pronunciation_rules WHERE scope=:s AND scope_ref=:r AND pattern=:p AND id<>:id');
            $clash->execute(['s' => $scope, 'r' => $ref, 'p' => $stored, 'id' => $editId]);
            if ($clash->fetch()) throw new InvalidArgumentException('Another rule in this layer already has that written form.');
            $u = $this->db()->prepare('UPDATE pronunciation_rules SET pattern=:p, replacement=:rep, case_sensitive=:cs, whole_word=:ww, match_type=:mt, note=:n, updated_at=CURRENT_TIMESTAMP WHERE id=:id AND scope=:s AND scope_ref=:r');
            $u->execute(['p' => $stored, 'rep' => $replacement, 'cs' => (int) $caseSensitive, 'ww' => (int) ($matchType === 'word'), 'mt' => $matchType, 'n' => $note, 'id' => $editId, 's' => $scope, 'r' => $ref]);
            if ($u->rowCount() === 0) throw new InvalidArgumentException('That rule no longer exists in this layer.');
            return;
        }
        $s = $this->db()->prepare(
            'INSERT INTO pronunciation_rules(scope,scope_ref,pattern,replacement,case_sensitive,whole_word,match_type,note)
             VALUES(:s,:r,:p,:rep,:cs,:ww,:mt,:n)
             ON CONFLICT(scope,scope_ref,pattern) DO UPDATE SET replacement=excluded.replacement, case_sensitive=excluded.case_sensitive,
               whole_word=excluded.whole_word, match_type=excluded.match_type, note=excluded.note, updated_at=CURRENT_TIMESTAMP'
        );
        $s->execute(['s' => $scope, 'r' => $ref, 'p' => $isRegex ? $pattern : $this->normalize($pattern), 'rep' => $replacement, 'cs' => (int) $caseSensitive,
            'ww' => (int) ($matchType === 'word'), 'mt' => $matchType, 'n' => $note]);
    }

    public const MATCH_TYPES = ['word', 'anywhere', 'regex'];

    /** How a rule row matches, also for rows from before the match type existed. */
    public static function typeOf(array $rule): string
    {
        $type = (string) ($rule['match_type'] ?? '');
        return in_array($type, self::MATCH_TYPES, true) ? $type : (((int) ($rule['whole_word'] ?? 1)) === 1 ? 'word' : 'anywhere');
    }

    /**
     * The user's pattern made safe inside any of the delimiters used here (/, ~): those characters are escaped where
     * the pattern has them unescaped. Escapes are read in pairs, so "\\/" (a backslash, then a slash) is handled.
     */
    public static function regexBody(string $pattern): string
    {
        $out = '';
        $n = strlen($pattern);
        for ($i = 0; $i < $n; $i++) {
            $c = $pattern[$i];
            if ($c === '\\' && $i + 1 < $n) { $out .= $c . $pattern[++$i]; continue; }
            $out .= ($c === '/' || $c === '~') ? '\\' . $c : $c;
        }
        return $out;
    }

    /** Pattern features that cannot work inside the combined pass (group numbers and names are shared there). */
    private const UNSUPPORTED = '/\(\?(?:P?<[A-Za-z_]|\'|P[=>]|R\)|[+-]?\d|\(|&)|\\\\(?:[1-9]|g|k)|\\\\Q/';

    /** A complete, ready-to-run pattern for a user regex. */
    public static function regexFull(string $pattern, bool $caseSensitive): string
    {
        return '~(?:' . self::regexBody($pattern) . ')~u' . ($caseSensitive ? '' : 'i');
    }

    /**
     * Null when the pattern is usable, otherwise a plain message. A pattern must compile, must not match an empty
     * string (it would match everywhere), and must not blow up the backtracking limit on awkward text.
     */
    public static function validateRegex(string $pattern, bool $caseSensitive = false): ?string
    {
        if (trim($pattern) === '') return 'Enter a pattern.';
        if (mb_strlen($pattern) > 400) return 'A pattern is limited to 400 characters.';
        $full = self::regexFull($pattern, $caseSensitive);
        $message = '';
        set_error_handler(static function (int $no, string $text) use (&$message): bool { $message = $text; return true; });
        $empty = preg_match($full, '');
        restore_error_handler();
        if ($empty === false) return 'This is not a valid pattern' . ($message !== '' ? ': ' . trim((string) preg_replace('/^preg_match\(\): (Compilation failed: )?/', '', $message)) : '.');
        if ($empty === 1) return 'This pattern can match nothing at all, so it would match everywhere. Make it require some text.';
        if (preg_match(self::UNSUPPORTED, $pattern) === 1) return 'Pattern rules cannot use back-references (\\1), named groups, recursion or \\Q...\\E. Plain groups ( ) and $1 in the spoken form work.';
        foreach (['I love Bajor and the station, said Kira.', "Sisko walked home. 'Quiet,' he said to O'Brien.", 'The 12 ships left at 5:30 on 3 March 2375.'] as $sample) {
            if (@preg_match_all($full, $sample, $found) > 0 && in_array('', $found[0], true)) {
                return 'This pattern can match zero characters in ordinary text (for example \\b or a look-ahead on its own), so it would insert its spoken form in odd places. Make it match at least one character.';
            }
        }
        // The JIT ignores the backtracking limit, so it is switched off while the pattern is stress-tested.
        $oldLimit = (string) ini_get('pcre.backtrack_limit');
        $oldJit = (string) ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '50000');
        ini_set('pcre.jit', '0');
        try {
            $samples = [str_repeat('a', 3000), str_repeat('ab ', 1000), str_repeat('1', 3000), str_repeat('The word, "x" ', 200), str_repeat('a', 40) . '!', str_repeat('x ', 40) . '!', str_repeat('ab', 30) . '!'];
            foreach ($samples as $sample) $samples[] = strtoupper($sample);       // a case-sensitive pattern may only blow up on capitals
            // PCRE gives up early when a character the pattern needs is missing, so also try runs followed by every character
            $every = ' abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789.,;:!?\'"-';
            foreach (['a', 'A', '1', 'ab', 'AB', 'x ', 'X '] as $run) $samples[] = str_repeat($run, 30) . '!' . $every;
            foreach ($samples as $sample) {
                if (@preg_match($full, $sample) === false && preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR) return 'This pattern is too complex and could make the page hang. Try something simpler.';
            }
        } finally {
            ini_set('pcre.backtrack_limit', $oldLimit);
            ini_set('pcre.jit', $oldJit);
        }
        return null;
    }

    public function setEnabled(int $ruleId, bool $enabled): void
    {
        $this->db()->prepare('UPDATE pronunciation_rules SET enabled=:e, updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['e' => (int) $enabled, 'id' => $ruleId]);
    }

    /**
     * Moves or copies one rule to another ruleset (default, a voice, a shared ruleset or a project).
     * A rule with the same written form already there is replaced. Returns 'created' or 'replaced'.
     */
    public function transfer(int $ruleId, string $toScope, string $toRef, bool $move): string
    {
        $s = $this->db()->prepare('SELECT * FROM pronunciation_rules WHERE id=:id');
        $s->execute(['id' => $ruleId]);
        $rule = $s->fetch();
        if (!$rule) throw new InvalidArgumentException('That rule no longer exists.');
        $toRef = $toScope === 'default' ? '' : $toRef;
        $this->assertLayer($toScope, $toRef);
        if ($rule['scope'] === $toScope && (string) $rule['scope_ref'] === $toRef) throw new InvalidArgumentException('The rule is already in that ruleset.');

        $db = $this->db();
        $exists = $db->prepare('SELECT 1 FROM pronunciation_rules WHERE scope=:s AND scope_ref=:r AND pattern=:p');
        $exists->execute(['s' => $toScope, 'r' => $toRef, 'p' => $rule['pattern']]);
        $replaced = (bool) $exists->fetchColumn();
        $db->beginTransaction();
        try {
            $db->prepare(
                'INSERT INTO pronunciation_rules(scope,scope_ref,pattern,replacement,case_sensitive,whole_word,match_type,enabled,note)
                 VALUES(:s,:r,:p,:rep,:cs,:ww,:mt,:en,:n)
                 ON CONFLICT(scope,scope_ref,pattern) DO UPDATE SET replacement=excluded.replacement, case_sensitive=excluded.case_sensitive,
                   whole_word=excluded.whole_word, match_type=excluded.match_type, enabled=excluded.enabled, note=excluded.note, updated_at=CURRENT_TIMESTAMP'
            )->execute(['s' => $toScope, 'r' => $toRef, 'p' => $rule['pattern'], 'rep' => $rule['replacement'], 'cs' => $rule['case_sensitive'], 'ww' => $rule['whole_word'], 'mt' => self::typeOf($rule), 'en' => $rule['enabled'], 'n' => $rule['note']]);
            if ($move) $db->prepare('DELETE FROM pronunciation_rules WHERE id=:id')->execute(['id' => $ruleId]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return $replaced ? 'replaced' : 'created';
    }

    /** A readable name for a ruleset, for messages. */
    public function layerName(string $scope, string $ref): string
    {
        return match ($scope) {
            'default' => 'Default',
            'voice' => 'Voice ' . $ref,
            'set' => 'Ruleset ' . (string) ($this->set($ref)['name'] ?? '?'),
            'project' => 'Project ' . (string) ($this->db()->query('SELECT title FROM projects WHERE id=' . $this->db()->quote($ref))->fetchColumn() ?: '?'),
            default => $scope,
        };
    }

    public function delete(int $ruleId): void
    {
        $this->db()->prepare('DELETE FROM pronunciation_rules WHERE id=:id')->execute(['id' => $ruleId]);
    }

    /**
     * Imports a JSON object {"written": "spoken", ...} into a layer. Returns the number of rules saved.
     * @param array<string,mixed> $map
     */
    public function importMap(string $scope, string $ref, array $map): int
    {
        $this->assertLayer($scope, $ref);
        $db = $this->db();
        $db->beginTransaction();
        try {
            $n = 0;
            foreach ($map as $written => $spoken) {
                if (!is_string($spoken)) throw new InvalidArgumentException('Every value must be text: "' . mb_substr((string) $written, 0, 40) . '" is not.');
                $this->save($scope, $ref, (string) $written, $spoken);
                $n++;
            }
            $db->commit();
            return $n;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public static function decodeJsonMap(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new InvalidArgumentException('Expected a JSON object like {"Bajor": "Bay-jor"}.');
        }
        if (count($data) > 5000) throw new InvalidArgumentException('That list has more than 5000 entries.');
        return $data;
    }

    // ----- rulesets (named, shared) -----

    /** @return array<int,array<string,mixed>> */
    public function sets(): array
    {
        return $this->db()->query(
            'SELECT s.*, (SELECT COUNT(*) FROM pronunciation_rules r WHERE r.scope=\'set\' AND r.scope_ref=s.id) AS rule_count,
                    (SELECT COUNT(*) FROM project_pronunciation_sets p WHERE p.set_id=s.id) AS project_count
             FROM pronunciation_sets s ORDER BY s.name COLLATE NOCASE'
        )->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function set(string $id): ?array
    {
        $s = $this->db()->prepare('SELECT * FROM pronunciation_sets WHERE id=:id');
        $s->execute(['id' => $id]);
        return $s->fetch() ?: null;
    }

    public function createSet(string $name, string $description = ''): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) throw new InvalidArgumentException('A ruleset name must be 1 to 100 characters.');
        $id = self::uuid();
        try {
            $this->db()->prepare('INSERT INTO pronunciation_sets(id,name,description) VALUES(:id,:n,:d)')->execute(['id' => $id, 'n' => $name, 'd' => mb_substr(trim($description), 0, 300)]);
        } catch (\PDOException $e) {
            throw new InvalidArgumentException('A ruleset with that name already exists.');
        }
        return $id;
    }

    public function deleteSet(string $id): void
    {
        $db = $this->db();
        $db->beginTransaction();
        $db->prepare("DELETE FROM pronunciation_rules WHERE scope='set' AND scope_ref=:id")->execute(['id' => $id]);
        $db->prepare('DELETE FROM project_pronunciation_sets WHERE set_id=:id')->execute(['id' => $id]);
        $db->prepare('DELETE FROM pronunciation_sets WHERE id=:id')->execute(['id' => $id]);
        $db->commit();
    }

    /** @return array<int,array<string,mixed>> sets linked to a project, in override order (later wins) */
    public function projectSets(string $projectId): array
    {
        $s = $this->db()->prepare('SELECT s.*, p.position FROM project_pronunciation_sets p JOIN pronunciation_sets s ON s.id=p.set_id WHERE p.project_id=:p ORDER BY p.position, s.name COLLATE NOCASE');
        $s->execute(['p' => $projectId]);
        return $s->fetchAll();
    }

    public function attachSet(string $projectId, string $setId): void
    {
        if (!$this->set($setId)) throw new InvalidArgumentException('That ruleset does not exist.');
        $pos = (int) $this->db()->query("SELECT COALESCE(MAX(position),0)+1 FROM project_pronunciation_sets WHERE project_id=" . $this->db()->quote($projectId))->fetchColumn();
        $this->db()->prepare('INSERT OR IGNORE INTO project_pronunciation_sets(project_id,set_id,position) VALUES(:p,:s,:pos)')->execute(['p' => $projectId, 's' => $setId, 'pos' => $pos]);
    }

    public function detachSet(string $projectId, string $setId): void
    {
        $this->db()->prepare('DELETE FROM project_pronunciation_sets WHERE project_id=:p AND set_id=:s')->execute(['p' => $projectId, 's' => $setId]);
    }

    // ----- resolving and applying -----

    /**
     * The rules in force for a voice and (optionally) a project, after layering.
     * @return array<string,array<string,mixed>> keyed by lowercase pattern; each has layer and layer_label
     */
    public function effective(?string $projectId, ?string $voice, array $extraSetIds = []): array
    {
        $layers = [['default', '', 'Default']];
        if ($voice !== null && $voice !== '') $layers[] = ['voice', $voice, 'Voice ' . $voice];
        // Rulesets applied on top of the voice without a project, for testing the set you are editing.
        $linked = $projectId !== null && $projectId !== '' ? array_column($this->projectSets($projectId), 'id') : [];
        foreach ($extraSetIds as $setId) {
            $set = $this->set((string) $setId);
            if ($set !== null && !in_array($set['id'], $linked, true)) $layers[] = ['set', (string) $set['id'], 'Ruleset ' . $set['name']];
        }
        if ($projectId !== null && $projectId !== '') {
            foreach ($this->projectSets($projectId) as $set) $layers[] = ['set', (string) $set['id'], 'Ruleset ' . $set['name']];
            $layers[] = ['project', $projectId, 'Project'];
        }
        $effective = [];
        foreach ($layers as $rank => [$scope, $ref, $label]) {
            foreach ($this->rules($scope, $ref) as $rule) {
                $key = self::ruleKey($rule);
                if ((int) $rule['enabled'] !== 1) {
                    unset($effective[$key]);        // a disabled rule switches off the same pattern from lower layers
                    continue;
                }
                // A rule for a word also decides its possessive, over a LOWER layer's separate rule for "word's".
                $possessive = $key . "'s";
                if (isset($effective[$possessive]) && $effective[$possessive]['rank'] < $rank) unset($effective[$possessive]);
                $effective[$key] = $rule + ['layer' => $scope, 'layer_label' => $label, 'rank' => $rank];
            }
        }
        return $effective;
    }

    /**
     * Rewrites text with the effective rules. Matching is one pass, longest pattern first, so a spoken form is never
     * rewritten again. Curly apostrophes are treated as straight ones.
     *
     * Besides the result and the rules that fired, it returns the text as pieces (what was written, what is spoken,
     * and why), which is how the chapter page marks the places where the text changed.
     *
     * @param array<string,array<string,mixed>> $effective
     * @return array{text:string,hits:array<string,int>,pieces:array<int,array<string,mixed>>}
     */
    public function apply(string $text, array $effective, bool $normalizeCaps = true): array
    {
        $text = str_replace(["\u{2019}", "\u{2018}"], "'", $text);
        if ($effective === [] && !$normalizeCaps) return ['text' => $text, 'hits' => [], 'pieces' => $text === '' ? [] : [self::plainPiece($text, 0)]];
        // Rules are tried in their order (see order()); at any one place in the text the first that matches wins.
        // Each rule has its own named group, so the rule that matched is known exactly (not looked up by its text).
        $parts = [];
        $byGroup = [];
        $n = 0;
        foreach (self::order(array_values($effective)) as $rule) {
            $name = '_r' . $n++;
            $cs = (int) $rule['case_sensitive'] === 1;
            if (self::typeOf($rule) === 'regex') {
                $inner = self::regexBody((string) $rule['pattern']);
                $parts[] = '(?<' . $name . '>' . ($cs ? '(?:' . $inner . ')' : '(?i:' . $inner . ')') . ')';
            } else {
                $body = preg_quote((string) $rule['pattern'], '/');
                if (!$cs) $body = '(?i:' . $body . ')';
                // A whole-word rule also covers the possessive: a rule for Bajor handles Bajor's and BAJOR'S too.
                if (self::typeOf($rule) === 'word') $body = self::WORD_BEFORE . $body . "(?:'[sS])?" . self::WORD_AFTER;
                $parts[] = '(?<' . $name . '>' . $body . ')';
            }
            $byGroup[$name] = $rule;
        }
        // Last alternative, so any rule wins over it: an ALL-CAPS word that no rule covers (Kokoro would spell it out).
        if ($normalizeCaps) {
            $parts[] = '(?<caps>' . self::CAPS_TOKEN . ')';
            $parts[] = '(?<poss>' . self::WORD_BEFORE . "\\p{N}+'S" . self::WORD_AFTER . ')';        // 9'S -> 9's
        }

        $hits = [];
        $pieces = [];
        $pos = 0;
        $found = @preg_match_all('/' . implode('|', $parts) . '/u', $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($found === false) {
            $regexRules = array_filter($effective, static fn (array $r): bool => self::typeOf($r) === 'regex');
            // a pattern rule broke the match (backtracking limit): carry on without pattern rules rather than lose the text
            if ($regexRules !== []) return $this->apply($text, array_filter($effective, static fn (array $r): bool => self::typeOf($r) !== 'regex'), $normalizeCaps);
            $found = 0;
        }
        if ($found) {
            foreach ($all as $m) {
                [$matched, $offset] = $m[0];
                if ($matched === '') continue;                      // a pattern that matched no characters changes nothing
                if ($offset > $pos) $pieces[] = self::plainPiece(substr($text, $pos, $offset - $pos), $pos);
                $pos = $offset + strlen($matched);
                if (isset($m['caps']) && $m['caps'][1] >= 0 && $m['caps'][0] !== '') {
                    $normal = self::normalCase($matched);
                    if ($normal === null || $normal === $matched) { $pieces[] = self::plainPiece($matched, $offset); continue; }
                    $hits['[caps] ' . $matched] = ($hits['[caps] ' . $matched] ?? 0) + 1;
                    $pieces[] = ['src' => $matched, 'src_start' => $offset, 'out' => $normal, 'kind' => 'caps', 'rule' => $matched, 'scope' => '', 'scope_ref' => '', 'label' => 'ALL-CAPS word'];
                    continue;
                }
                if (isset($m['poss']) && $m['poss'][1] >= 0 && $m['poss'][0] !== '') {
                    $pieces[] = ['src' => $matched, 'src_start' => $offset, 'out' => substr($matched, 0, -1) . 's', 'kind' => 'caps', 'rule' => $matched, 'scope' => '', 'scope_ref' => '', 'label' => "ALL-CAPS 's"];
                    continue;
                }
                $rule = null;
                foreach ($byGroup as $name => $candidate) {
                    if (isset($m[$name]) && $m[$name][1] >= 0 && $m[$name][0] !== '') { $rule = $candidate; break; }
                }
                if ($rule === null) { $pieces[] = self::plainPiece($matched, $offset); continue; }
                if (self::typeOf($rule) === 'regex') {
                    $out = self::expand((string) $rule['replacement'], $text, $offset, $matched, $rule);
                } else {
                    // the possessive a word rule took along: "Bajor's" spoken as "Bay-jor's"
                    $suffix = preg_match("/'[sS]\\z/", $matched) === 1 && mb_strtolower($matched) !== mb_strtolower((string) $rule['pattern']) ? "'s" : '';
                    $out = $suffix !== '' ? self::possessive((string) $rule['replacement']) : (string) $rule['replacement'];
                }
                $out = self::unglueMarkup($out, substr($text, max(0, $offset - 4), min(4, $offset)), substr($text, $pos, 4));
                if ($out === $matched) { $pieces[] = self::plainPiece($matched, $offset); continue; }
                $hits[$rule['pattern']] = ($hits[$rule['pattern']] ?? 0) + 1;
                $piece = ['src' => $matched, 'src_start' => $offset, 'out' => $out, 'kind' => 'rule', 'rule' => (string) $rule['pattern'],
                    'scope' => (string) ($rule['scope'] ?? ($rule['layer'] ?? '')), 'scope_ref' => (string) ($rule['scope_ref'] ?? ''), 'label' => (string) ($rule['layer_label'] ?? '')];
                if (self::typeOf($rule) === 'regex') $piece['match'] = 'regex';
                $pieces[] = $piece;
            }
        }
        if ($pos < strlen($text)) $pieces[] = self::plainPiece(substr($text, $pos), $pos);
        return ['text' => implode('', array_column($pieces, 'out')), 'hits' => $hits, 'pieces' => $pieces];
    }

    /**
     * The possessive of a rule's spoken form. Plain text just takes 's. Exact-sounds markup takes it inside, because
     * Kokoro drops an 's written after the markup: [Bareil](/bəɹˈIl/) becomes [Bareil's](/bəɹˈIlz/), with "s" after a
     * voiceless sound (Kirk's) and "ɪz" after a hissing one (Ross's), as English does.
     */
    public static function possessive(string $spoken): string
    {
        if (!preg_match('~^\[([^\]\n]+)\]\(/([^/\n]+)/\)$~u', $spoken, $m)) return $spoken . "'s";
        $sounds = rtrim($m[2]);
        $last = mb_substr((string) preg_replace('/[ˈˌː\s]+$/u', '', $sounds), -1);
        $ending = in_array($last, ['s', 'z', 'ʃ', 'ʒ', 'ʧ', 'ʤ'], true) ? 'ɪz' : (in_array($last, ['p', 't', 'k', 'f', 'θ'], true) ? 's' : 'z');
        return '[' . $m[1] . "'s](/" . $sounds . $ending . '/)';
    }

    /** Exact-sounds markup, [word](/sounds/). */
    public const MARKUP = '\[[^\]\n]+\]\(\/[^\/\n]+\/\)';

    /**
     * Kokoro drops letters written right against exact-sounds markup: "[holo](/hˈɑlO/)deck" is read as "holo". So the
     * markup is kept apart from them with a space, both inside a rule's own output and against the text around it
     * ($before and $after: the characters next to the match). "holodeck" with an inside-words rule becomes "holo deck".
     */
    public static function unglueMarkup(string $out, string $before = '', string $after = ''): string
    {
        if (!preg_match('/' . self::MARKUP . '/u', $out)) return $out;
        $out = (string) preg_replace(['/(' . self::MARKUP . ')(?=\p{L}|\p{N})/u', '/(?<=\p{L}|\p{N})(' . self::MARKUP . ')/u'], ['$1 ', ' $1'], $out);
        if (preg_match('/' . self::MARKUP . '$/u', $out) && preg_match('/^[\p{L}\p{N}]/u', $after)) $out .= ' ';
        if (preg_match('/^' . self::MARKUP . '/u', $out) && preg_match('/[\p{L}\p{N}]$/u', $before)) $out = ' ' . $out;
        return $out;
    }

    /**
     * The spoken form of a regex rule: $1 or \1 stand for what the pattern's groups matched, $0 for the whole match.
     * The pattern is run again from the match position so look-behind and look-ahead see the real surrounding text.
     * @param array<string,mixed> $rule
     */
    private static function expand(string $template, string $text, int $offset, string $matched, array $rule): string
    {
        $groups = [0 => $matched];
        $again = '~\G(?:' . self::regexBody((string) $rule['pattern']) . ')~u' . ((int) $rule['case_sensitive'] === 1 ? '' : 'i');
        if (@preg_match($again, $text, $found, 0, $offset) === 1) $groups = $found;
        return (string) preg_replace_callback('~\\\\\$|\$\{(\d+)(?::([a-z]+))?\}|\$(\d+)|\\\\(\d+)~', static function (array $x) use ($groups): string {
            if ($x[0] === '\\$') return '$';                      // \$ is a dollar sign, not a group
            $named = ($x[1] ?? '') !== '';
            $n = (int) ($named ? $x[1] : (($x[3] ?? '') !== '' ? $x[3] : ($x[4] ?? '0')));
            return self::transform((string) ($groups[$n] ?? ''), $named ? (string) ($x[2] ?? '') : '');
        }, $template);
    }

    /** Ways a remembered part can be changed in a spoken form, written as a dollar-brace group such as {1:upper}. */
    public const TRANSFORMS = ['upper', 'lower', 'title', 'first', 'dash', 'space', 'digits'];

    private static function transform(string $value, string $how): string
    {
        $chars = static fn (string $s): array => preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine'];
        return match ($how) {
            'upper' => mb_strtoupper($value),
            'lower' => mb_strtolower($value),
            'title' => mb_convert_case($value, MB_CASE_TITLE, 'UTF-8'),
            'first' => mb_strtoupper(mb_substr($value, 0, 1)) . mb_substr($value, 1),
            'dash' => implode('-', $chars($value)),
            'space' => implode(' ', $chars($value)),
            'digits' => implode(' ', array_map(static fn (string $c): string => ctype_digit($c) ? $words[(int) $c] : $c, $chars($value))),
            default => $value,
        };
    }

    /** @return array<string,mixed> */
    public static function plainPiece(string $text, int $start): array
    {
        return ['src' => $text, 'src_start' => $start, 'out' => $text, 'kind' => 'plain', 'rule' => '', 'scope' => '', 'scope_ref' => '', 'label' => ''];
    }

    /**
     * Edges of a whole word. An apostrophe belongs to a word only between letters (O'Brien, WASN'T), so a word right
     * after an opening single quote, or right before a closing one, is still a whole word: 'Bajor is home,' he said.
     */
    public const WORD_BEFORE = '(?<![\p{L}\p{N}_])(?<![\p{L}\p{N}]\')';
    public const WORD_AFTER = '(?![\p{L}\p{N}_])(?!\'\p{L})';

    /** An ALL-CAPS word: capitals and digits, optionally joined by apostrophes or hyphens (STARBASE, WASN'T, NCC-1701). */
    private const CAPS_TOKEN = self::WORD_BEFORE . '\p{Lu}[\p{Lu}\p{N}]*(?:[\'-][\p{Lu}\p{N}]+)*' . self::WORD_AFTER;

    /** The key a rule has among the effective rules: its pattern, ignoring capitals unless the rule matches case. */
    public static function ruleKey(array $rule): string
    {
        return (int) ($rule['case_sensitive'] ?? 0) === 1 ? "\0cs" . (string) $rule['pattern'] : mb_strtolower((string) $rule['pattern']);
    }

    /**
     * STARBASE becomes Starbase, WASN'T becomes Wasn't. Null means leave it: a single letter, or a Roman numeral
     * (II, IV, XII), which a rule should decide.
     */
    public static function normalCase(string $token): ?string
    {
        $letters = preg_replace('/[^\p{L}]/u', '', $token) ?? '';
        if (mb_strlen($letters) < 2) return null;
        if (preg_match('/^M{0,3}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3})$/', $letters) && !preg_match('/[\'-]/', $token)) return null;
        $lower = mb_strtolower($token);
        return preg_replace_callback('/\p{L}/u', static fn (array $m): string => mb_strtoupper($m[0]), $lower, 1) ?? $lower;
    }

    /**
     * Adds temporary rules on top of the effective ones, to try a change before saving it.
     * @param array<string,array<string,mixed>> $effective
     * @param array<int,array{pattern:string,replacement:string}> $temporary
     * @return array<string,array<string,mixed>>
     */
    public function withTemporary(array $effective, array $temporary): array
    {
        foreach (array_slice($temporary, 0, 20) as $t) {
            $type = in_array((string) ($t['match_type'] ?? 'word'), self::MATCH_TYPES, true) ? (string) ($t['match_type'] ?? 'word') : 'word';
            $case = !empty($t['case_sensitive']) ? 1 : 0;
            $pattern = trim((string) ($t['pattern'] ?? ''));
            if ($type !== 'regex') $pattern = str_replace(["\u{2019}", "\u{2018}"], "'", $pattern);
            if ($pattern === '' || mb_strlen($pattern) > ($type === 'regex' ? 400 : 100) || mb_strlen((string) ($t['replacement'] ?? '')) > 200) continue;
            if ($type === 'regex' && self::validateRegex($pattern, (bool) $case) !== null) continue;      // an unusable trial pattern is ignored
            $effective[self::ruleKey(['pattern' => $pattern, 'case_sensitive' => $case])] = [
                'pattern' => $pattern, 'replacement' => (string) ($t['replacement'] ?? ''), 'case_sensitive' => $case, 'whole_word' => (int) ($type === 'word'),
                'match_type' => $type, 'enabled' => 1, 'layer' => 'temp', 'layer_label' => 'Trying it now', 'rank' => 99,
            ];
        }
        return $effective;
    }

    /**
     * Every ALL-CAPS word in the given texts that no rule covers, with how often it occurs and what it becomes.
     * @param string[] $texts
     * @param array<string,array<string,mixed>> $effective
     * @return array<int,array{token:string,becomes:?string,count:int}>
     */
    public static function capsAudit(array $texts, array $effective): array
    {
        $counts = [];
        foreach ($texts as $text) {
            $text = str_replace(["\u{2019}", "\u{2018}"], "'", $text);
            if (preg_match_all('/' . self::CAPS_TOKEN . '/u', $text, $m)) {
                foreach ($m[0] as $token) {
                    if (isset($effective[mb_strtolower($token)]) || isset($effective[self::ruleKey(['pattern' => $token, 'case_sensitive' => 1])])) continue;
                    if (mb_strlen((string) preg_replace('/[^\p{L}]/u', '', $token)) < 2) continue;   // "I", "A": nothing to decide
                    $counts[$token] = ($counts[$token] ?? 0) + 1;
                }
            }
        }
        $rows = [];
        foreach ($counts as $token => $n) {
            $normal = self::normalCase((string) $token);
            $rows[] = ['token' => (string) $token, 'becomes' => $normal, 'count' => $n];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['count'], $a['token']] <=> [$a['count'], $b['token']]);
        return $rows;
    }

    // ----- internals -----

    private function assertLayer(string $scope, string $ref): void
    {
        switch ($scope) {
            case 'default':
                if ($ref !== '') throw new InvalidArgumentException('The default layer has no reference.');
                return;
            case 'voice':
                if (!KokoroClient::validVoice($ref)) throw new InvalidArgumentException('That voice name is not valid.');
                return;
            case 'set':
                if (!$this->set($ref)) throw new InvalidArgumentException('That ruleset does not exist.');
                return;
            case 'project':
                $s = $this->db()->prepare('SELECT 1 FROM projects WHERE id=:id');
                $s->execute(['id' => $ref]);
                if (!$s->fetchColumn()) throw new InvalidArgumentException('That project does not exist.');
                return;
            default:
                throw new InvalidArgumentException('Unknown pronunciation layer.');
        }
    }

    private function normalize(string $pattern): string
    {
        return str_replace(["\u{2019}", "\u{2018}"], "'", $pattern);
    }

    private function db(): PDO
    {
        return Database::connection();
    }

    private static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 15) | 64);
        $d[8] = chr((ord($d[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
