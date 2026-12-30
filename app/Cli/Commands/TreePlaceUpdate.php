<?php

/**
 * webtrees: online genealogy
 * Copyright (C) 2026 webtrees development team
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace Fisharebest\Webtrees\Cli\Commands;

use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Session;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function explode;
use function fclose;
use function fgetcsv;
use function fopen;
use function in_array;
use function is_file;
use function preg_replace_callback;
use function str_ends_with;
use function strlen;
use function trim;

/**
 * Local command.  Apply a CSV of place-name replacements (search, replace, action columns) to the PLAC lines of the
 * individuals and families in a tree, the way the "Update place names" data fix does for one pair, but for many.
 * A PLAC line matches a row when it equals the row's search text or ends with ", " + search; the longest matching row
 * wins and is applied once (rows are never chained).  Without --apply nothing is written.
 */
final class TreePlaceUpdate extends AbstractCommand
{
    public function __construct(
        private readonly TreeService $tree_service,
        private readonly UserService $user_service,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName(name: 'tree-places')
            ->setDescription(description: 'Apply a CSV of place-name replacements to a tree (dry run unless --apply)')
            ->addArgument(name: 'tree', mode: InputArgument::REQUIRED, description: 'The name of the tree')
            ->addArgument(name: 'csv', mode: InputArgument::REQUIRED, description: 'CSV with search, replace and action columns')
            ->addOption(name: 'actions', mode: InputOption::VALUE_REQUIRED, description: 'Row actions to use', default: 'auto,proposed')
            ->addOption(name: 'apply', mode: InputOption::VALUE_NONE, description: 'Write the changes (as pending changes unless the administrator auto-accepts)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle(input: $input, output: $output);
        $tree  = $this->tree_service->all()->get($this->stringArgument(input: $input, name: 'tree'));
        $file  = $this->stringArgument(input: $input, name: 'csv');
        $apply = $this->boolOption(input: $input, name: 'apply');
        $use   = explode(',', $this->stringOption(input: $input, name: 'actions'));

        if ($tree === null) {
            $io->error(message: 'No such tree.');

            return Command::FAILURE;
        }

        if (!is_file($file)) {
            $io->error(message: 'No such file: ' . $file);

            return Command::FAILURE;
        }

        // Rows: search => replace.
        $rows   = [];
        $handle = fopen($file, 'rb');
        $header = fgetcsv($handle, null, ',', '"', '');

        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row = array_combine($header, $row);

            if (in_array($row['action'], $use, true) && $row['search'] !== $row['replace'] && $row['search'] !== '') {
                $rows[$row['search']] = $row['replace'];
            }
        }

        fclose($handle);

        $administrator = $this->user_service->administrators()->first();

        if ($administrator === null) {
            $io->error(message: 'There is no administrator account to run the update as.');

            return Command::FAILURE;
        }

        Session::put('wt_user', $administrator->id());

        $auto_accept = $administrator->getPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS) === '1';
        $hits        = [];
        $records     = 0;
        $lines       = 0;

        $xrefs = [
            'individual' => DB::query(table: 'individuals')->whereEqual('i_file', $tree->id())->pluck('i_id'),
            'family'     => DB::query(table: 'families')->whereEqual('f_file', $tree->id())->pluck('f_id'),
        ];

        foreach ($xrefs as $type => $list) {
            foreach ($list as $xref) {
                $record = $type === 'individual'
                    ? Registry::individualFactory()->make($xref, $tree)
                    : Registry::familyFactory()->make($xref, $tree);

                if (!$record instanceof GedcomRecord) {
                    continue;
                }

                $old = $record->gedcom();
                $new = preg_replace_callback(
                    '/(\n2 PLAC )([^\n]*)/',
                    static function (array $m) use ($rows, &$hits, &$lines): string {
                        $best = null;

                        foreach ($rows as $search => $replace) {
                            if (($m[2] === $search || str_ends_with($m[2], ', ' . $search)) && ($best === null || strlen($search) > strlen($best))) {
                                $best = $search;
                            }
                        }

                        if ($best === null) {
                            return $m[0];
                        }

                        $place = substr($m[2], 0, strlen($m[2]) - strlen($best)) . $rows[$best];
                        $hits[$best][] = [$m[2], $place];
                        $lines++;

                        return $m[1] . $place;
                    },
                    $old,
                );

                if ($new !== $old) {
                    $records++;

                    if ($apply) {
                        $record->updateRecord($new, false);
                    }
                }
            }
        }

        foreach ($hits as $search => $list) {
            $io->writeln(sprintf('%4d  %s  =>  %s   e.g. %s  =>  %s', count($list), $search, $rows[$search], $list[0][0], $list[0][1]));
        }

        $unused = array_diff(array_keys($rows), array_keys($hits));
        $io->writeln('');
        $io->writeln(sprintf('%d rows used, %d rows matched nothing%s', count($hits), count($unused), $unused === [] ? '' : ': ' . implode(' | ', $unused)));
        $io->writeln(sprintf('%d place lines in %d records %s', $lines, $records, $apply ? ($auto_accept ? 'changed and accepted' : 'changed as PENDING changes (review under Pending changes)') : 'would change (dry run, nothing written)'));

        return Command::SUCCESS;
    }
}
