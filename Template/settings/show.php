<div class="page-header"><h2><?= t('Switchboard') ?></h2></div>

<?php $saveUrl = $this->url->href('SwitchboardSettingsController', 'save', ['plugin' => 'Switchboard']); ?>
<div data-slot="settings-page" data-layout="split" data-scope="user">
    <form method="post" action="<?= $saveUrl ?>" data-settings-form>
        <?= $this->form->csrf() ?>
        <section data-slot="settings-section">
            <header><h3><?= t('Shortcuts') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-kind="toggle" data-width="xs">
                    <?= $this->form->label(t('Single-key shortcuts'), 'switchboard-single-keys') ?>
                    <p class="form-help" data-part="desc" id="switchboard-single-keys-desc">
                        <?= t('Opens the command palette with / when no field has focus. Turn it off if a screen reader or another tool uses that key.') ?>
                    </p>
                    <div data-part="control">
                        <input type="checkbox" role="switch" data-slot="switch"
                               id="form-switchboard-single-keys" name="single_keys" value="1"
                               aria-describedby="switchboard-single-keys-desc" <?= $singleKeys ? 'checked' : '' ?>>
                        <p data-part="error" id="switchboard-single-keys-error" hidden></p>
                    </div>
                </div>
            </div>
        </section>
        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Recent commands') ?></h3></header>
        <div data-part="body">
            <div data-slot="setting" data-kind="action">
                <span data-part="label"><?= t('Recent commands') ?></span>
                <p class="form-help" data-part="desc">
                    <?= t("Clears the commands the palette lists first for you. Other people's lists stay.") ?>
                </p>
                <div data-part="control">
                    <form method="post" action="<?= $saveUrl ?>">
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="clear" value="1">
                        <button type="submit" class="btn"><?= t('Clear recent commands') ?></button>
                    </form>
                </div>
            </div>
        </div>
    </section>
</div>
