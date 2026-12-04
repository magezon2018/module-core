<?php
/**
 * Magezon
 *
 * This source file is subject to the Magezon Software License, which is available at https://www.magezon.com/license
 * Do not edit or add to this file if you wish to upgrade the to newer versions in the future.
 * If you wish to customize this module for your needs.
 * Please refer to https://www.magezon.com for more information.
 *
 * @category  Magezon
 * @package   Magezon_Core
 * @copyright Copyright (C) 2026 Magezon (https://www.magezon.com)
 */
declare(strict_types=1);

namespace Magezon\Core\Model\Message;

use Magento\Framework\Module\FullModuleList;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Notification\MessageInterface;

/**
 * Two generations of one product installed, and the layer that arbitrates
 * between them missing.
 *
 * ## Why this is worth interrupting a merchant for
 *
 * Both generations of a Magezon builder edit the SAME field — a column that
 * belongs to Magento (`cms_page.content`, `email_template.template_text`), so
 * there is no slot to claim. With both installed and no compat module, they do
 * not take turns: they BOTH mount. Measured 2026-09-16 on editor-smoke with
 * Magezon_EmailBuilderCompat disabled — one template rendered Email Builder 1's
 * AngularJS host AND Email Builder 2's Convert button at once.
 *
 * That is not a degraded state the merchant can work around, and nothing else
 * reports it: the page answers 200, both editors look installed, and which one
 * wins the field is decided by whichever script ran last.
 *
 * ## Why the pairs are DECLARED, never derived from the names
 *
 * `Magezon_XBuilder2` + `Magezon_XBuilder` does not imply `Magezon_XBuilderCompat`
 * exists or should. **Magezon_PopupBuilder is the counter-example**: it has both
 * generations and deliberately no compat layer, because the two do not contend
 * for a field — the gen2 module removes the predecessor's block by NAME in its
 * own layout, which is a removal, not a dependency. A name-derived rule would
 * demand a module that should not exist.
 *
 * So each gen2 module declares its own requirement in its own `di.xml`, and a
 * product with nothing to arbitrate declares nothing. This class holds no
 * product knowledge: it is handed a table and reports on it.
 *
 * ## The two states are different, and the message says which
 *
 * `ModuleList::has()` reads `config.php` and answers **enabled**;
 * `FullModuleList::has()` reads the declarations on disk and answers
 * **present**. A merchant who has the module but disabled needs a different
 * sentence from one who never installed it, and telling the second to "enable"
 * it sends them looking for something that is not there.
 */
class CompatModuleRequired implements MessageInterface
{
    public const IDENTITY = 'magezon_compat_module_required';

    /**
     * @var FullModuleList
     */
    private $fullModuleList;

    /**
     * @var ModuleListInterface
     */
    private $moduleList;

    /**
     * Declared pairs, keyed by an arbitrary name so a later `di.xml` can
     * replace one entry without restating the others.
     *
     * Each entry: `predecessor`, `successor`, `compat`, and a human `label`
     * for the product, since a module name is not what a merchant calls it.
     *
     * @var array<string, array{predecessor: string, successor: string, compat: string, label: string}>
     */
    private $pairs;

    /**
     * @param FullModuleList      $fullModuleList
     * @param ModuleListInterface $moduleList
     * @param array               $pairs
     */
    public function __construct(
        FullModuleList $fullModuleList,
        ModuleListInterface $moduleList,
        array $pairs = []
    ) {
        $this->fullModuleList = $fullModuleList;
        $this->moduleList     = $moduleList;
        $this->pairs          = $pairs;
    }

    /**
     * @return string
     */
    public function getIdentity()
    {
        return self::IDENTITY;
    }

    /**
     * @return bool
     */
    public function isDisplayed()
    {
        return !empty($this->getUnsatisfied());
    }

    /**
     * @return \Magento\Framework\Phrase|string
     */
    public function getText()
    {
        $lines = [];

        foreach ($this->getUnsatisfied() as $pair) {
            $lines[] = $this->fullModuleList->has($pair['compat'])
                ? (string) __(
                    '%1: %2 is installed but disabled. Enable it — until then both'
                    . ' editors mount on the same field and which one opens is undefined.',
                    $pair['label'],
                    $pair['compat']
                )
                : (string) __(
                    '%1: %2 and %3 are both enabled, but %4 is not installed.'
                    . ' Install it — until then both editors mount on the same field'
                    . ' and which one opens is undefined.',
                    $pair['label'],
                    $pair['predecessor'],
                    $pair['successor'],
                    $pair['compat']
                );
        }

        return implode(' ', $lines);
    }

    /**
     * MAJOR, not CRITICAL.
     *
     * The field still opens and nothing is lost on disk, so this is not the
     * class of failure that justifies a banner a merchant cannot dismiss — the
     * same reasoning `Magezon\PageBuilder2\Model\Message\MigrationStatus`
     * records for its own severities. It is above NOTICE because the merchant
     * cannot discover it any other way.
     *
     * @return int
     */
    public function getSeverity()
    {
        return self::SEVERITY_MAJOR;
    }

    /**
     * The declared pairs whose compat layer is not enabled, with both
     * generations enabled.
     *
     * A pair whose predecessor is absent needs no arbitration — that is the
     * ordinary single-generation install, and the overwhelming majority.
     *
     * @return array
     */
    private function getUnsatisfied(): array
    {
        $unsatisfied = [];

        foreach ($this->pairs as $pair) {
            if (!isset($pair['predecessor'], $pair['successor'], $pair['compat'])) {
                continue;
            }

            if (!$this->moduleList->has($pair['predecessor'])
                || !$this->moduleList->has($pair['successor'])
            ) {
                continue;
            }

            // BOTH, not either. `ModuleList::has()` reads `config.php`, so a
            // module deleted from disk while still listed there reads as
            // satisfied — measured 2026-09-16 on editor-smoke: the compat
            // module moved out of `app/code` with its `config.php` entry left
            // at 1 silenced this message entirely, while `module:status`
            // reported "Module does not exist". Asking disk AND config closes
            // that, and costs nothing in the ordinary case.
            if ($this->fullModuleList->has($pair['compat'])
                && $this->moduleList->has($pair['compat'])
            ) {
                continue;
            }

            $pair['label'] = $pair['label'] ?? $pair['successor'];
            $unsatisfied[] = $pair;
        }

        return $unsatisfied;
    }
}
