<div class="page-header"><h2><?= t('Switchboard') ?></h2></div>

<div data-slot="settings-page" data-layout="split">
    <form method="post" action="<?= $this->url->href('SwitchboardSettingsController', 'adminSave', ['plugin' => 'Switchboard']) ?>" data-settings-form>
        <?= $this->form->csrf() ?>
        <section data-slot="settings-section">
            <header><h3><?= t('External search providers') ?></h3></header>
            <div data-part="body">
                <?php if ($providers === []): ?>
                    <p><?= t('No external search providers registered') ?></p>
                <?php endif ?>
                <?php foreach ($providers as $id => $providerTitle): ?>
                    <?php $providerId = $this->text->e($id); ?>
                    <div data-slot="setting" data-kind="toggle" data-width="xs">
                        <?= $this->form->label($providerTitle, 'switchboard-provider-'.$providerId) ?>
                        <p class="form-help" data-part="desc" id="switchboard-provider-description-<?= $providerId ?>">
                            <?= t('Include results from this provider in Switchboard search for users who can access it.') ?>
                        </p>
                        <div data-part="control">
                            <input type="checkbox" role="switch" data-slot="switch"
                                   id="form-switchboard-provider-<?= $providerId ?>" name="providers[]" value="<?= $providerId ?>"
                                   aria-describedby="switchboard-provider-description-<?= $providerId ?>"
                                   <?= in_array($id, $enabled, true) ? 'checked' : '' ?>>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>
        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>
</div>
