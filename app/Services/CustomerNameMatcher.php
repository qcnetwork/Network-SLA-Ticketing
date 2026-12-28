<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Collection;

/**
 * Finds the customers a hand-typed name may stand for. Names on the OLTs are typed freely ("JimanGembong",
 * "Khasan Bisri"), so they are compared without case, spaces and punctuation, and by how the words sound.
 */
class CustomerNameMatcher
{
    /** Titles and abbreviations typed on one side and not the other; they say nothing about who it is. */
    private const TITLES = ['bu', 'ibu', 'pak', 'bpk', 'mas', 'mbak', 'h', 'hj', 'nok', 'm', 'muh', 'rt', 'rw', 'desa', 'perum', 'isolir'];

    /** @var array<string, list<Customer>> by name key */
    private array $byName = [];

    /** @var array<string, list<string>> name keys holding a letter pair */
    private array $pairs = [];

    /** @var list<array{0: Customer, 1: array<string, int>, 2: array<string, int>}> customer, name words, name and address words */
    private array $words = [];

    /** @param  Collection<int, Customer>  $customers  with code, name and address */
    public function __construct(Collection $customers)
    {
        foreach ($customers as $customer) {
            $this->byName[$this->key($customer->name)][] = $customer;
        }
    }

    public static function forDirectory(): self
    {
        return new self(Customer::query()->get(['id', 'code', 'name', 'address']));
    }

    public function key(mixed $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $name));
    }

    /** @return list<Customer> */
    public function exact(mixed $name): array
    {
        return $this->byName[$this->key($name)] ?? [];
    }

    /**
     * The customers whose names are most alike, as [percent, customer].
     *
     * @return list<array{0: int, 1: Customer}>
     */
    public function closest(string $name, int $limit = 3): array
    {
        if ($this->pairs === []) {
            foreach (array_keys($this->byName) as $key) {
                foreach ($this->letterPairs((string) $key) as $pair) {
                    $this->pairs[$pair][] = (string) $key;
                }
            }
        }
        $key = $this->key($name);
        $shared = [];
        foreach ($this->letterPairs($key) as $pair) {
            foreach ($this->pairs[$pair] ?? [] as $other) {
                $shared[$other] = ($shared[$other] ?? 0) + 1;
            }
        }
        foreach ($shared as $other => $count) {
            $shared[$other] = $count / (strlen($key) + strlen((string) $other));
        }
        arsort($shared);

        // The letter pairs narrow it down cheaply; the real comparison is only for the best of them.
        $found = [];
        foreach (array_slice(array_keys($shared), 0, 25) as $other) {
            similar_text($key, (string) $other, $percent);
            foreach ($this->byName[$other] as $customer) {
                $found[] = [(int) floor($percent), $customer];
            }
        }
        usort($found, fn ($a, $b) => $b[0] <=> $a[0]);

        return array_slice($found, 0, $limit);
    }

    /**
     * The customers having every word of the name in their own name or address, the first word in the name:
     * "Jiman Gembong" is the "Jiman" living in Gembong.
     *
     * @return list<Customer>
     */
    public function withSameWords(string $name): array
    {
        if ($this->words === []) {
            foreach ($this->byName as $customers) {
                foreach ($customers as $customer) {
                    $own = array_flip($this->soundWords($customer->name));
                    $this->words[] = [$customer, $own, $own + array_flip($this->soundWords((string) $customer->address))];
                }
            }
        }
        $words = $this->soundWords($name);
        if (count($words) < 2) {
            return [];
        }
        $found = [];
        foreach ($this->words as [$customer, $own, $all]) {
            if (isset($own[$words[0]]) && array_diff_key(array_flip($words), $all) === []) {
                $found[] = $customer;
            }
        }

        return $found;
    }

    /**
     * The words of a name ("JimanGembong" is two), each as it sounds: Khasan and Hasan, Syarif and Sarif alike.
     *
     * @return list<string>
     */
    private function soundWords(string $text): array
    {
        $words = preg_split('/[^A-Za-z0-9]+/', preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $text), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_diff(array_map(strtolower(...), $words), self::TITLES);

        return array_values(array_map(fn (string $word) => preg_replace('/(.)\1+/', '$1', strtr($word, [
            'kh' => 'h', 'ch' => 'h', 'sy' => 's', 'sh' => 's', 'ts' => 's', 'dz' => 's', 'dh' => 'd', 'th' => 't', 'gh' => 'g',
            'oe' => 'u', 'q' => 'k', 'v' => 'f', 'p' => 'f', 'y' => 'i', 'z' => 's',
        ])), $words));
    }

    /** @return list<string> */
    private function letterPairs(string $key): array
    {
        $pairs = [];
        for ($i = 0; $i < strlen($key) - 1; $i++) {
            $pairs[substr($key, $i, 2)] = true;
        }

        return array_map(strval(...), array_keys($pairs));
    }
}
