<a data-slot="switchboard-trigger" data-variant="search"
   href="<?= $this->url->href('SwitchboardPageController', 'index', ['plugin' => 'Switchboard'] + $switchboardContext) ?>"
   aria-label="<?= $this->text->e(t('Search and commands')) ?> (Ctrl+K)" aria-keyshortcuts="Control+K Meta+K">
    <i class="fa fa-search" aria-hidden="true"></i>
    <span><?= t('Search or jump to…') ?></span>
    <kbd data-slot="switchboard-shortcut" aria-hidden="true">Ctrl K</kbd>
</a>
