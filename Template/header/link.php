<?php if (empty($switchboardShell)): ?>
<li><?= $this->url->link(t('Search and commands'), 'SwitchboardPageController', 'index', ['plugin' => 'Switchboard'] + $switchboardContext) ?></li>
<?php endif ?>
