/* global caidelAdmin */
(function ($) {
    'use strict';

    $(function () {

        // --- Settings: one form, one save bar, a marker per card ---
        //
        // Every card used to carry its own Save button, and every one of them
        // submitted the same form. Now the form has one bar at the bottom; each
        // card shows an "Unsaved changes" marker while it differs from what was
        // loaded, the bar names those cards, and leaving the page with unsaved
        // edits asks first.

        var $settingsForm = $('#caidel-settings-form');
        var $saveButton = $('#caidel-save');
        var $discardButton = $('#caidel-discard');
        var $saveStatus = $('#caidel-save-status');
        var i18n = caidelAdmin.i18n || {};

        function getFieldState($field) {
            if ($field.is(':checkbox') || $field.is(':radio')) {
                return $field.is(':checked') ? '1' : '0';
            }

            if ($field.is('select[multiple]')) {
                var selected = $field.val() || [];
                return selected.join('||');
            }

            return String($field.val());
        }

        function setFieldState($field, value) {
            if ($field.is(':checkbox') || $field.is(':radio')) {
                $field.prop('checked', value === '1');
                return;
            }

            if ($field.is('select[multiple]')) {
                $field.val(value ? value.split('||') : []);
                return;
            }

            $field.val(value);
        }

        function getTrackedFields($card) {
            return $card.find('input[name], select[name], textarea[name]').filter(function () {
                return !$(this).is(':button, :submit, :reset, [type="hidden"]');
            });
        }

        function cardTitle($card) {
            return $card.find('h2').first().clone().children().remove().end().text().trim();
        }

        function refreshFormState() {
            var $dirty = $('.caidel-editable-card.is-dirty');
            var isDirty = $dirty.length > 0;

            $saveButton.prop('disabled', !isDirty);
            $discardButton.prop('disabled', !isDirty);
            $('.caidel-save-bar').toggleClass('is-dirty', isDirty);

            if (isDirty) {
                var names = $dirty.map(function () { return cardTitle($(this)); }).get().join(', ');
                $saveStatus.text((i18n.unsavedIn || 'Unsaved changes in: %s').replace('%s', names));
                window.onbeforeunload = function () { return i18n.leaveUnsaved || 'You have unsaved settings.'; };
            } else {
                $saveStatus.text(i18n.noChanges || '');
                window.onbeforeunload = null;
            }
        }

        function refreshCardState($card) {
            var isDirty = false;

            getTrackedFields($card).each(function () {
                var $field = $(this);
                if ($field.data('initialValue') !== getFieldState($field)) {
                    isDirty = true;
                    return false;
                }
                return undefined;
            });

            $card.toggleClass('is-dirty', isDirty);
            $card.find('.caidel-card__dirty').prop('hidden', !isDirty);
            // A card with unsaved edits never folds away under them.
            if (isDirty && $card.is('details')) {
                $card.prop('open', true);
            }
            refreshFormState();
        }

        $('.caidel-editable-card').each(function () {
            var $card = $(this);

            getTrackedFields($card).each(function () {
                var $field = $(this);
                $field.data('initialValue', getFieldState($field));
            });

            refreshCardState($card);
        });

        $(document).on('input change', '.caidel-editable-card input[name], .caidel-editable-card select[name], .caidel-editable-card textarea[name]', function () {
            refreshCardState($(this).closest('.caidel-editable-card'));
        });

        $discardButton.on('click', function (e) {
            e.preventDefault();
            $('.caidel-editable-card').each(function () {
                var $card = $(this);
                getTrackedFields($card).each(function () {
                    var $field = $(this);
                    setFieldState($field, $field.data('initialValue'));
                });
                refreshCardState($card);
            });
        });

        $settingsForm.on('submit', function () {
            // The save is the one navigation that must not be questioned.
            window.onbeforeunload = null;
        });

        // A field the browser refuses to submit must be visible to be fixed.
        if ($settingsForm.length) {
            $settingsForm[0].addEventListener('invalid', function (e) {
                $(e.target).closest('details.caidel-acc').prop('open', true);
            }, true);
        }

        // --- Accordions: one open at a time, remembered per screen ---
        //
        // Native <details>, so they work without this; this only keeps one
        // open, remembers the merchant's choice, honours a #deep-link, and
        // never folds a card that holds unsaved edits or an open editor.

        var accPage = (window.location.search.match(/[?&]page=([\w-]+)/) || [])[1] || 'caidel';
        var accKey = 'caidel:acc:' + accPage;
        var $accs = $('details.caidel-acc');

        function accRemember(id) {
            try {
                window.localStorage.setItem(accKey, id || '');
            } catch (err) {
                // Private mode or storage disabled: nothing to remember with.
            }
        }

        function accRecall() {
            try {
                return window.localStorage.getItem(accKey) || '';
            } catch (err) {
                return '';
            }
        }

        function accBusy($acc) {
            return $acc.hasClass('is-dirty') || $acc.find('.caidel-rule.is-editing').length > 0;
        }

        function accOpen(id, scroll) {
            var $target = $('#' + id).filter('details.caidel-acc');
            if (!$target.length) {
                return false;
            }
            $accs.not($target).each(function () {
                if (!accBusy($(this))) {
                    $(this).prop('open', false);
                }
            });
            $target.prop('open', true);
            accRemember(id);
            if (scroll && $target[0].scrollIntoView) {
                $target[0].scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
            return true;
        }

        if ($accs.length) {
            var hash = window.location.hash.replace(/^#/, '');
            if (!(hash && accOpen(hash, true))) {
                var remembered = accRecall();
                if (remembered) {
                    accOpen(remembered, false);
                }
            }

            $accs.each(function () {
                this.addEventListener('toggle', function () {
                    var $this = $(this);
                    if (this.open) {
                        $accs.not($this).each(function () {
                            if (!accBusy($(this))) {
                                $(this).prop('open', false);
                            }
                        });
                        accRemember(this.id);
                    } else if (accRecall() === this.id) {
                        accRemember('');
                    }
                });
            });

            $(window).on('hashchange', function () {
                var target = window.location.hash.replace(/^#/, '');
                if (target) {
                    accOpen(target, true);
                }
            });
        }

        // --- CSV Export ---

        var $button = $('#caidel-export-button');
        var $status = $('#caidel-export-status');

        $button.on('click', function (e) {
            e.preventDefault();
            $status.text('Exporting...');
            $button.prop('disabled', true);

            var form = $('<form>', {
                method: 'POST',
                action: caidelAdmin.ajaxUrl,
            });

            form.append($('<input>', { type: 'hidden', name: 'action', value: 'caidel_export_csv' }));
            form.append($('<input>', { type: 'hidden', name: 'nonce', value: caidelAdmin.nonce }));

            $('body').append(form);
            form.submit();
            form.remove();

            $status.text('Export initiated. Check your downloads.');
            $button.prop('disabled', false);
        });

        // --- Knowledge Export (ZIP) ---

        var $knowledgeButton = $('#caidel-knowledge-button');
        var $knowledgeStatus = $('#caidel-knowledge-status');

        $knowledgeButton.on('click', function (e) {
            e.preventDefault();

            $knowledgeStatus.text('Collecting site knowledge. Large catalogues can take a minute.');
            $knowledgeButton.prop('disabled', true);

            var includePrivateCoupons = $('#caidel-knowledge-private-coupons').is(':checked') ? '1' : '0';

            var form = $('<form>', {
                method: 'POST',
                action: caidelAdmin.ajaxUrl
            });

            form.append($('<input>', { type: 'hidden', name: 'action', value: 'caidel_export_knowledge' }));
            form.append($('<input>', { type: 'hidden', name: 'nonce', value: caidelAdmin.knowledgeNonce }));
            form.append($('<input>', { type: 'hidden', name: 'include_private_coupons', value: includePrivateCoupons }));

            $('body').append(form);
            form.trigger('submit');
            form.remove();

            window.setTimeout(function () {
                $knowledgeStatus.text('Export requested. The ZIP appears in your downloads once the site finishes collecting.');
                $knowledgeButton.prop('disabled', false);
            }, 2000);
        });

        // --- Connect / unpair / resync ---
        //
        // Three buttons, one shape: disable, say what is happening, post, say
        // what happened, reload so the Settings screen reflects the new state
        // rather than being patched by hand here.

        var $signupStatus = $('#caidel-signup-status');

        function signupAction(action, $button, workingText, doneText, extra) {
            $button.prop('disabled', true);
            $signupStatus.text(workingText).removeClass('caidel-error');

            $.post(caidelAdmin.ajaxUrl, $.extend({ action: action, nonce: caidelAdmin.signupNonce }, extra || {}))
                .done(function (reply) {
                    if (reply && reply.success) {
                        $signupStatus.text((reply.data && reply.data.message) || doneText);
                        window.setTimeout(function () { window.location.reload(); }, 900);
                        return;
                    }
                    var message = (reply && reply.data && reply.data.message) || '';
                    $signupStatus.text(caidelAdmin.i18n.failed + ' ' + message).addClass('caidel-error');
                    $button.prop('disabled', false);
                })
                .fail(function () {
                    $signupStatus.text(caidelAdmin.i18n.failed + ' ' + 'no reply').addClass('caidel-error');
                    $button.prop('disabled', false);
                });
        }

        $(document).on('click', '#caidel-connect', function (e) {
            e.preventDefault();
            signupAction('caidel_connect', $(this), caidelAdmin.i18n.connecting, caidelAdmin.i18n.connected);
        });

        $(document).on('click', '#caidel-unpair', function (e) {
            e.preventDefault();
            if (!window.confirm(caidelAdmin.i18n.confirmErase)) {
                return;
            }
            signupAction('caidel_unpair', $(this), caidelAdmin.i18n.unpairing, caidelAdmin.i18n.unpaired);
        });

        $(document).on('click', '#caidel-resync', function (e) {
            e.preventDefault();
            signupAction('caidel_resync', $(this), caidelAdmin.i18n.resyncing, '');
        });

        // Sync from the screen: each request sends for about ten seconds and
        // reports how far the run is; the loop continues while there is more.
        // A shop whose scheduled tasks never run still gets its catalogue sent.
        var $syncPanel = $('#caidel-sync-panel');
        var syncing = false;
        var syncNoReply = 0;

        function syncFormat(template, a, b) {
            return String(template).replace('%1$s', a).replace('%2$s', b).replace('%s', a);
        }

        function syncShow(data) {
            var p = data.progress || {};
            var $progress = $syncPanel.find('.caidel-sync-progress');
            if (p.running) {
                $progress.prop('hidden', false);
                $progress.find('.caidel-progress-fill').css('width', (p.percent || 0) + '%');
                $progress.find('[role="progressbar"]').attr('aria-valuenow', p.percent || 0);
                $('#caidel-sync-progress-text').text(syncFormat(caidelAdmin.i18n.syncProgress, Number(p.done || 0).toLocaleString(), Number(p.total || 0).toLocaleString()));
            } else if (data.more) {
                $progress.prop('hidden', true);
                $signupStatus.text(caidelAdmin.i18n.syncChanges).removeClass('caidel-error');
            }
        }

        function syncStep(manual) {
            syncing = true;
            $('#caidel-sync-now').prop('disabled', true);

            $.post(caidelAdmin.ajaxUrl, { action: 'caidel_sync_step', nonce: caidelAdmin.signupNonce, manual: manual ? 1 : 0 })
                .done(function (reply) {
                    if (!reply || !reply.success) {
                        syncing = false;
                        $('#caidel-sync-now').prop('disabled', false);
                        $signupStatus.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                        return;
                    }

                    var data = reply.data || {};
                    syncNoReply = 0;
                    syncShow(data);

                    if (data.error) {
                        syncing = false;
                        $('#caidel-sync-now').prop('disabled', false);
                        $signupStatus.text(caidelAdmin.i18n.syncFailed + ' ' + data.error).addClass('caidel-error');
                        return;
                    }

                    if (data.waiting) {
                        syncing = false;
                        $('#caidel-sync-now').prop('disabled', false);
                        $signupStatus.text(syncFormat(caidelAdmin.i18n.syncWaiting, new Date(data.waiting * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }))).addClass('caidel-error');
                        return;
                    }

                    if (data.busy) {
                        $signupStatus.text(caidelAdmin.i18n.syncBusy).removeClass('caidel-error');
                        window.setTimeout(function () { syncStep(false); }, 3000);
                        return;
                    }

                    if (data.more) {
                        window.setTimeout(function () { syncStep(false); }, 250);
                        return;
                    }

                    syncing = false;
                    if (data.done) {
                        var $progress = $syncPanel.find('.caidel-sync-progress');
                        $progress.find('.caidel-progress-fill').css('width', '100%');
                        $progress.find('[role="progressbar"]').attr('aria-valuenow', 100);
                        $('#caidel-sync-progress-text').text(syncFormat(caidelAdmin.i18n.syncProgress, Number(data.sent || 0).toLocaleString(), Number(data.sent || 0).toLocaleString()));
                    }
                    $signupStatus.text(caidelAdmin.i18n.syncDone).removeClass('caidel-error');
                    window.setTimeout(function () { window.location.reload(); }, 1200);
                })
                .fail(function () {
                    // A step can outlive the browser's patience on a slow
                    // commit; the run is saved, so ask again rather than stop,
                    // but not forever.
                    syncNoReply += 1;
                    if (syncNoReply > 5) {
                        syncing = false;
                        $('#caidel-sync-now').prop('disabled', false);
                        $signupStatus.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                        return;
                    }
                    window.setTimeout(function () { syncStep(false); }, 5000);
                });
        }

        $(document).on('click', '#caidel-sync-now', function (e) {
            e.preventDefault();
            if (!syncing) {
                syncStep(true);
            }
        });

        if ($syncPanel.length && '1' === String($syncPanel.data('autostart'))) {
            syncStep(false);
        }

        // Query Viewer: an empty upper bound means "up to the moment Show
        // results is pressed", and the field says "Now" while it is empty and
        // not being typed in. The × puts it back to now.
        function refreshDatetime($input) {
            var $wrap = $input.closest('.caidel-datetime');
            $wrap.toggleClass('is-empty', '' === $input.val() && !$input.is(':focus'));
        }

        $(document).on('change input focus blur', '.caidel-datetime input', function () {
            refreshDatetime($(this));
        });

        $(document).on('click', '.caidel-viewer-now', function (e) {
            e.preventDefault();
            var $input = $(this).closest('.caidel-datetime').find('input');
            $input.val('');
            refreshDatetime($input);
        });

        $(document).on('click', '#caidel-reconcile', function (e) {
            e.preventDefault();
            signupAction('caidel_reconcile', $(this), caidelAdmin.i18n.checking, '');
        });

        // --- Agents: instructions and private policies ---
        //
        // One form per card. Edit fills it from the row's data attributes and
        // flips the button labels; Save posts and reloads, so the list, the
        // counters and the audit lines are rendered by PHP rather than patched
        // here. The character cap follows the scope: an everywhere instruction
        // may be longer than a category one.

        var $rulesStatus = $('#caidel-rules-status');

        function ruleCap($form) {
            var scope = $form.find('input[name="scope"]:checked').val();
            return parseInt(scope === 'categories' ? $form.data('categoryChars') : $form.data('globalChars'), 10);
        }

        function refreshRuleForm($form) {
            var cap = ruleCap($form);
            var $text = $form.find('textarea[name="text"]');
            var scope = $form.find('input[name="scope"]:checked').val();
            // The preference form has no text at all; a preference is a control
            // and a strength, not a sentence.
            var length = $text.length ? String($text.val() || '').length : 0;

            $text.attr('maxlength', cap);
            $form.find('.caidel-rules-cap').text(cap);
            $form.find('.caidel-rules-count').text(length)
                .toggleClass('caidel-error', length > cap);
            $form.find('.caidel-scope__terms').prop('disabled', scope !== 'categories');
        }

        $('.caidel-rule-form').each(function () {
            refreshRuleForm($(this));
        });

        $(document).on('input change', '.caidel-rule-form textarea[name="text"], .caidel-rule-form input[name="scope"]', function () {
            refreshRuleForm($(this).closest('.caidel-rule-form'));
        });

        // The preference form: the category picker only means something for
        // the "a category first" control.
        $(document).on('change', '.caidel-rule-form select[name="control"]', function () {
            $(this).closest('.caidel-rule-form').find('.caidel-preference__targets').prop('disabled', $(this).val() !== 'category');
        });
        $('.caidel-rule-form select[name="control"]').trigger('change');

        function ruleMessage(text, isError) {
            $rulesStatus.text(text).toggleClass('caidel-error', !!isError);
            if (isError) {
                $('html, body').animate({ scrollTop: $rulesStatus.offset().top - 60 }, 200);
            }
        }

        $(document).on('click', '.caidel-rule-edit', function (e) {
            e.preventDefault();
            var $row = $(this).closest('.caidel-rule');
            var $card = $row.closest('.caidel-card');
            var $form = $card.find('.caidel-rule-form');
            var terms = String($row.data('terms') || '').split(',');

            $form.find('input[name="rule_id"]').val($row.data('ruleId'));
            $form.find('input[name="title"]').val($row.data('title'));
            $form.find('textarea[name="text"]').val($row.data('text'));
            $form.find('input[name="priority"]').val($row.data('priority'));
            // A preference's structured fields; absent on the other two forms.
            if ($row.data('control')) {
                var targets = String($row.data('targets') || '').split(',');
                $form.find('select[name="control"]').val($row.data('control')).trigger('change');
                $form.find('input[name="strength"][value="' + $row.data('strength') + '"]').prop('checked', true);
                $form.find('.caidel-preference__targets input[type="checkbox"]').each(function () {
                    $(this).prop('checked', targets.indexOf(String($(this).val())) !== -1);
                });
            }
            // The radio for "everywhere" may be disabled because one exists;
            // the one being edited is that one, so it must be selectable.
            $form.find('input[name="scope"]').prop('disabled', false);
            $form.find('input[name="scope"][value="' + $row.data('scope') + '"]').prop('checked', true);
            $form.find('.caidel-scope__checklist input[type="checkbox"]').each(function () {
                $(this).prop('checked', terms.indexOf(String($(this).val())) !== -1);
            });
            $form.find('.caidel-rule-cancel').prop('hidden', false);
            $form.find('.caidel-rule-form__title').data('original', $form.find('.caidel-rule-form__title').text())
                .text(caidelAdmin.i18n.editing + ': ' + ($row.data('title') || String($row.data('text')).slice(0, 40)));
            $('.caidel-rule').removeClass('is-editing');
            $row.addClass('is-editing');
            refreshRuleForm($form);
            $form.find('textarea[name="text"]').trigger('focus');
        });

        $(document).on('click', '.caidel-rule-cancel', function (e) {
            e.preventDefault();
            window.location.reload();
        });

        // Support posts a real form; a second click must not send a request twice.
        $(document).on('submit', '.caidel-support-form', function () {
            $(this).find('button[type="submit"]').prop('disabled', true);
        });

        $(document).on('submit', '.caidel-rule-form', function (e) {
            e.preventDefault();
            var $form = $(this);
            var $button = $form.find('.caidel-rule-save');
            var terms = [];

            var targets = [];

            // The scope checklist and, on the preference form, the targets
            // checklist are both category lists; they are told apart by the
            // fieldset each sits in.
            $form.find('.caidel-scope__checklist input[type="checkbox"]:checked').each(function () {
                if ($(this).closest('.caidel-preference__targets').length) {
                    targets.push($(this).val());
                } else {
                    terms.push($(this).val());
                }
            });

            $button.prop('disabled', true);
            ruleMessage(caidelAdmin.i18n.saving, false);

            $.post(caidelAdmin.ajaxUrl, {
                action: 'caidel_rule_save',
                nonce: caidelAdmin.rulesNonce,
                rule_type: $form.data('ruleType'),
                rule_id: $form.find('input[name="rule_id"]').val(),
                title: $form.find('input[name="title"]').val() || '',
                text: $form.find('textarea[name="text"]').val() || '',
                scope: $form.find('input[name="scope"]:checked').val(),
                terms: terms,
                priority: $form.find('input[name="priority"]').val() || 0,
                control: $form.find('select[name="control"]').val() || '',
                strength: $form.find('input[name="strength"]:checked').val() || 'medium',
                targets: targets
            })
                .done(function (reply) {
                    if (reply && reply.success) {
                        ruleMessage((reply.data && reply.data.message) || '', false);
                        window.setTimeout(function () { window.location.reload(); }, 700);
                        return;
                    }
                    ruleMessage(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || ''), true);
                    $button.prop('disabled', false);
                })
                .fail(function () {
                    ruleMessage(caidelAdmin.i18n.failed + ' no reply', true);
                    $button.prop('disabled', false);
                });
        });

        $(document).on('click', '.caidel-rule-delete', function (e) {
            e.preventDefault();
            if (!window.confirm(caidelAdmin.i18n.confirmDelete)) {
                return;
            }
            var $row = $(this).closest('.caidel-rule');
            ruleMessage(caidelAdmin.i18n.deleting, false);

            $.post(caidelAdmin.ajaxUrl, {
                action: 'caidel_rule_delete',
                nonce: caidelAdmin.rulesNonce,
                rule_id: $row.data('ruleId')
            })
                .done(function (reply) {
                    if (reply && reply.success) {
                        ruleMessage((reply.data && reply.data.message) || '', false);
                        window.setTimeout(function () { window.location.reload(); }, 700);
                        return;
                    }
                    ruleMessage(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || ''), true);
                })
                .fail(function () {
                    ruleMessage(caidelAdmin.i18n.failed + ' no reply', true);
                });
        });

        // --- Operator access (Settings) ---

        var $operatorStatus = $('#caidel-operator-status');

        function operatorAction(action, $button, workingText, doneText) {
            $button.prop('disabled', true);
            $operatorStatus.text(workingText).removeClass('caidel-error');

            $.post(caidelAdmin.ajaxUrl, { action: action, nonce: caidelAdmin.operatorNonce })
                .done(function (reply) {
                    if (reply && reply.success) {
                        $operatorStatus.text((reply.data && reply.data.message) || doneText);
                        window.setTimeout(function () { window.location.reload(); }, 900);
                        return;
                    }
                    $operatorStatus.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                    $button.prop('disabled', false);
                })
                .fail(function () {
                    $operatorStatus.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                    $button.prop('disabled', false);
                });
        }

        $(document).on('click', '#caidel-operator-enable', function (e) {
            e.preventDefault();
            operatorAction('caidel_operator_enable', $(this), caidelAdmin.i18n.enabling, caidelAdmin.i18n.enabled);
        });

        $(document).on('click', '#caidel-operator-revoke', function (e) {
            e.preventDefault();
            if (!window.confirm(caidelAdmin.i18n.confirmRevoke)) {
                return;
            }
            operatorAction('caidel_operator_revoke', $(this), caidelAdmin.i18n.revoking, '');
        });

        // --- Automations (Agents screen) ---

        $(document).on('submit', '.caidel-automation', function (e) {
            e.preventDefault();
            var $form = $(this);
            var $status = $('#caidel-automation-status');
            var $button = $form.find('button[type="submit"]').prop('disabled', true);

            $.post(caidelAdmin.ajaxUrl, {
                action: 'caidel_operator_automation',
                nonce: caidelAdmin.operatorNonce,
                automation: $form.data('automation'),
                enabled: $form.find('input[name="enabled"]').is(':checked') ? 1 : 0,
                mode: $form.find('[name="mode"]').val(),
                instructions: $form.find('textarea[name="instructions"]').val(),
                hour: $form.find('select[name="hour"]').val() || '',
                weekday: $form.find('select[name="weekday"]').val() || ''
            })
                .done(function (reply) {
                    if (reply && reply.success) {
                        $status.text(reply.data.message || '').removeClass('caidel-error');
                    } else {
                        $status.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                    }
                    $button.prop('disabled', false);
                })
                .fail(function () {
                    $status.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                    $button.prop('disabled', false);
                });
        });

        // --- Run a scheduled automation or agent now (Agents screen, Dashboard) ---

        $(document).on('click', '.caidel-run-now', function (e) {
            e.preventDefault();
            var $button = $(this).prop('disabled', true);
            var $status = $($button.data('status') || '#caidel-automation-status');

            $.post(caidelAdmin.ajaxUrl, {
                action: 'caidel_operator_run_now',
                nonce: caidelAdmin.operatorNonce,
                automation: $button.data('automation')
            })
                .done(function (reply) {
                    if (reply && reply.success) {
                        $status.text(reply.data.message || '').removeClass('caidel-error');
                    } else {
                        $status.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                        $button.prop('disabled', false);
                    }
                })
                .fail(function () {
                    $status.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                    $button.prop('disabled', false);
                });
        });

        // --- The merchant's own agents (Agents screen) ---
        //
        // Create and save post to the backend through the plugin; the list is
        // rendered by PHP from the backend's listing, so a change reloads.

        $(document).on('change', '.caidel-agent-form select[name="trigger_base"]', function () {
            var $form = $(this).closest('.caidel-agent-form');
            var value = $(this).val();
            $form.find('.caidel-agent__weekday').prop('hidden', value !== 'schedule:weekly');
            $form.find('.caidel-agent__at').prop('hidden', value !== 'schedule:weekly' && value !== 'schedule:daily');
        });

        $(document).on('submit', '.caidel-agent-form', function (e) {
            e.preventDefault();
            var $form = $(this);
            var $status = $('#caidel-agent-status');
            var $button = $form.find('button[type="submit"]').prop('disabled', true);
            var trigger = $form.find('select[name="trigger_base"]').val();
            if (trigger === 'schedule:weekly') {
                trigger += ':' + $form.find('select[name="weekday"]').val();
            }
            var groups = [];
            $form.find('input[name="groups[]"]:checked').each(function () { groups.push($(this).val()); });

            $.post(caidelAdmin.ajaxUrl, {
                action: 'caidel_operator_agent_save',
                nonce: caidelAdmin.operatorNonce,
                agent: $form.data('agent') || '',
                name: $form.find('input[name="name"]').val(),
                task: $form.find('textarea[name="task"]').val(),
                trigger: trigger,
                groups: groups,
                hour: $form.find('select[name="hour"]').val() || '',
                mode: $form.find('select[name="mode"]').val(),
                enabled: $form.find('input[name="enabled"]').is(':checkbox') ? ($form.find('input[name="enabled"]').is(':checked') ? 1 : 0) : 1
            })
                .done(function (reply) {
                    if (reply && reply.success) {
                        $status.text(reply.data.message || '').removeClass('caidel-error');
                        if (!$form.data('agent')) {
                            window.setTimeout(function () { window.location.reload(); }, 600);
                        } else {
                            $button.prop('disabled', false);
                        }
                    } else {
                        $status.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                        $button.prop('disabled', false);
                    }
                })
                .fail(function () {
                    $status.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                    $button.prop('disabled', false);
                });
        });

        $(document).on('click', '.caidel-agent__delete', function (e) {
            e.preventDefault();
            var $form = $(this).closest('.caidel-agent-form');
            var $status = $('#caidel-agent-status');
            if (!window.confirm(caidelAdmin.i18n.confirmDeleteAgent || 'Delete this agent?')) {
                return;
            }
            $.post(caidelAdmin.ajaxUrl, {
                action: 'caidel_operator_agent_delete',
                nonce: caidelAdmin.operatorNonce,
                agent: $form.data('agent')
            })
                .done(function (reply) {
                    if (reply && reply.success) {
                        $form.slideUp(150, function () { $form.remove(); });
                        $status.text('').removeClass('caidel-error');
                    } else {
                        $status.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                    }
                })
                .fail(function () {
                    $status.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                });
        });

        // --- Vocabulary ---
        //
        // A build posts and polls until the backend says done, then reloads: the
        // list is rendered by PHP. A decision posts per row and reloads too, so
        // the counts, the badge and the row's state are one renderer's truth.

        var $vocabStatus = $('#caidel-vocab-status');

        function vocabPost(data) {
            return $.post(caidelAdmin.ajaxUrl, $.extend({ nonce: caidelAdmin.vocabNonce }, data));
        }

        function vocabPoll() {
            vocabPost({ action: 'caidel_vocabulary_status' })
                .done(function (reply) {
                    if (!reply || !reply.success) {
                        $vocabStatus.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                        return;
                    }
                    if (reply.data.run && reply.data.run.running) {
                        window.setTimeout(vocabPoll, 3000);
                        return;
                    }
                    window.location.reload();
                })
                .fail(function () {
                    $vocabStatus.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                });
        }

        $(document).on('click', '#caidel-vocab-build', function (e) {
            e.preventDefault();
            var $button = $(this).prop('disabled', true);
            $vocabStatus.text(caidelAdmin.i18n.vocabBuilding || '').removeClass('caidel-error');
            vocabPost({ action: 'caidel_vocabulary_build' })
                .done(function (reply) {
                    if (reply && reply.success) {
                        $vocabStatus.text(reply.data.message || '');
                        window.setTimeout(vocabPoll, 1500);
                    } else {
                        $vocabStatus.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                        $button.prop('disabled', false);
                    }
                })
                .fail(function () {
                    $vocabStatus.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                    $button.prop('disabled', false);
                });
        });

        $(document).on('click', '.caidel-vocab__act', function (e) {
            e.preventDefault();
            var $button = $(this);
            var $row = $button.closest('.caidel-vocab');
            var data = { action: 'caidel_vocabulary_decide', entry: $row.data('entry') };
            var verb = $button.data('verb');
            if (verb === 'drop') {
                // The × on a chip: this phrase does not belong in this group.
                data.drop = $button.data('phrase');
                if (!data.drop) { return; }
            } else if (verb === 'merge') {
                data.into = $row.find('select[name="into"]').val();
                if (!data.into) { return; }
            } else if (verb === 'save') {
                data.term = $row.find('input[name="term"]').val();
            } else {
                data.status = verb;
                if (verb === 'confirmed') {
                    data.term = $row.find('input[name="term"]').val();
                }
            }
            $row.find('button').prop('disabled', true);
            vocabPost(data)
                .done(function (reply) {
                    if (reply && reply.success) {
                        $vocabStatus.text(reply.data.message || '').removeClass('caidel-error');
                        window.setTimeout(function () { window.location.reload(); }, 500);
                    } else {
                        $vocabStatus.text(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || '')).addClass('caidel-error');
                        $row.find('button').prop('disabled', false);
                    }
                })
                .fail(function () {
                    $vocabStatus.text(caidelAdmin.i18n.failed + ' no reply').addClass('caidel-error');
                    $row.find('button').prop('disabled', false);
                });
        });

        if ($('#caidel-vocab-run').data('running')) {
            window.setTimeout(vocabPoll, 3000);
        }

        // --- Suggestions ---
        //
        // Every decision posts and reloads, like the rules: the list, the diff
        // and the badge are rendered by PHP from the backend's listing, and
        // patching them here would be a second renderer to keep honest. The one
        // thing that runs without a reload is the poll while drafts are being
        // written, because a merchant who pressed the button should watch them
        // land rather than refresh by hand.

        var $suggestStatus = $('#caidel-suggest-status');
        var $suggestRun = $('#caidel-suggest-run');

        function suggestMessage(text, isError) {
            $suggestStatus.text(text).toggleClass('caidel-error', !!isError);
        }

        function suggestPost(data) {
            return $.post(caidelAdmin.ajaxUrl, $.extend({ nonce: caidelAdmin.suggestNonce }, data));
        }

        function suggestReloadSoon() {
            window.setTimeout(function () { window.location.reload(); }, 800);
        }

        function suggestPoll() {
            suggestPost({ action: 'caidel_suggestions_status' })
                .done(function (reply) {
                    if (!reply || !reply.success) {
                        return;
                    }
                    var run = reply.data.run || {};
                    $('#caidel-suggest-run-sentence').text(reply.data.message || '');
                    if (run.status === 'drafting' || run.running) {
                        window.setTimeout(suggestPoll, 5000);
                        return;
                    }
                    window.location.reload();
                });
        }

        if ($suggestRun.length && $suggestRun.data('drafting') === 1) {
            window.setTimeout(suggestPoll, 4000);
        }

        $(document).on('click', '#caidel-suggest-look', function (e) {
            e.preventDefault();
            var $button = $(this).prop('disabled', true);
            suggestMessage(caidelAdmin.i18n.looking, false);

            suggestPost({ action: 'caidel_suggestions_run' })
                .done(function (reply) {
                    if (reply && reply.success) {
                        suggestMessage(reply.data.message || '', false);
                        var run = reply.data.run || {};
                        if (run.status === 'drafting') {
                            window.setTimeout(suggestPoll, 4000);
                        } else {
                            suggestReloadSoon();
                        }
                        return;
                    }
                    suggestMessage(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || ''), true);
                    $button.prop('disabled', false);
                })
                .fail(function () {
                    suggestMessage(caidelAdmin.i18n.failed + ' no reply', true);
                    $button.prop('disabled', false);
                });
        });

        function suggestDecide($card, decision, extra, workingText) {
            $card.find('button').prop('disabled', true);
            suggestMessage(workingText, false);

            return suggestPost($.extend({
                action: 'caidel_suggestions_decide',
                suggestion_id: $card.data('suggestionId'),
                decision: decision
            }, extra || {}));
        }

        function suggestSettle($card, reply) {
            if (reply && reply.success) {
                suggestMessage((reply.data && reply.data.message) || '', false);
                $card.addClass('caidel-suggestion--decided');
                return true;
            }
            suggestMessage(caidelAdmin.i18n.failed + ' ' + ((reply && reply.data && reply.data.message) || ''), true);
            $card.find('button').prop('disabled', false);
            return false;
        }

        $(document).on('click', '.caidel-suggest-accept', function (e) {
            e.preventDefault();
            var $card = $(this).closest('.caidel-suggestion');
            suggestDecide($card, 'accept', {}, caidelAdmin.i18n.applying)
                .done(function (reply) { if (suggestSettle($card, reply)) { suggestReloadSoon(); } })
                .fail(function () { suggestSettle($card, null); });
        });

        $(document).on('click', '.caidel-suggest-modify', function (e) {
            e.preventDefault();
            var $card = $(this).closest('.caidel-suggestion');
            $card.find('.caidel-suggestion__deny').prop('hidden', true);
            $card.find('.caidel-suggestion__modify').prop('hidden', false).find('textarea').trigger('focus');
        });

        $(document).on('click', '.caidel-suggest-deny', function (e) {
            e.preventDefault();
            var $card = $(this).closest('.caidel-suggestion');
            $card.find('.caidel-suggestion__modify').prop('hidden', true);
            $card.find('.caidel-suggestion__deny').prop('hidden', false).find('input').trigger('focus');
        });

        $(document).on('click', '.caidel-suggest-cancel', function (e) {
            e.preventDefault();
            $(this).closest('.caidel-suggestion').find('.caidel-suggestion__modify, .caidel-suggestion__deny').prop('hidden', true);
        });

        $(document).on('click', '.caidel-suggest-modify-save', function (e) {
            e.preventDefault();
            var $card = $(this).closest('.caidel-suggestion');
            suggestDecide($card, 'modify', { text: $card.find('.caidel-suggest-text').val() }, caidelAdmin.i18n.applying)
                .done(function (reply) { if (suggestSettle($card, reply)) { suggestReloadSoon(); } })
                .fail(function () { suggestSettle($card, null); });
        });

        $(document).on('click', '.caidel-suggest-deny-confirm', function (e) {
            e.preventDefault();
            var $card = $(this).closest('.caidel-suggestion');
            suggestDecide($card, 'deny', { reason: $card.find('.caidel-suggest-reason').val() }, caidelAdmin.i18n.declining)
                .done(function (reply) { if (suggestSettle($card, reply)) { suggestReloadSoon(); } })
                .fail(function () { suggestSettle($card, null); });
        });

        $(document).on('click', '.caidel-suggest-undo', function (e) {
            e.preventDefault();
            if (!window.confirm(caidelAdmin.i18n.confirmUndo)) {
                return;
            }
            var $card = $(this).closest('.caidel-suggestion');
            suggestDecide($card, 'undo', {}, caidelAdmin.i18n.undoing)
                .done(function (reply) { if (suggestSettle($card, reply)) { suggestReloadSoon(); } })
                .fail(function () { suggestSettle($card, null); });
        });

        // Bulk accept, one at a time in order, stopping at the first failure so
        // a stale draft mid-list does not leave the merchant guessing which of
        // the rest went through.
        $(document).on('click', '#caidel-suggest-bulk', function (e) {
            e.preventDefault();
            if (!window.confirm(caidelAdmin.i18n.confirmBulk)) {
                return;
            }
            var $cards = $('.caidel-suggestion[data-drafted="1"]').filter(function () {
                return $(this).find('.caidel-suggest-accept').length > 0;
            });
            var total = $cards.length;
            var index = 0;
            $(this).prop('disabled', true);

            function next() {
                if (index >= total) {
                    suggestReloadSoon();
                    return;
                }
                var $card = $cards.eq(index);
                index += 1;
                suggestDecide($card, 'accept', {}, caidelAdmin.i18n.bulkProgress.replace('%1$d', index).replace('%2$d', total))
                    .done(function (reply) {
                        if (suggestSettle($card, reply)) {
                            next();
                        }
                    })
                    .fail(function () { suggestSettle($card, null); });
            }

            next();
        });

        // --- Query Viewer answer panel ---
        //
        // The detail is already in the page, one hidden block per row: the server
        // rendered it from rows it had in memory, so opening a panel is a move,
        // not a fetch. Nothing here builds markup, which keeps every bit of
        // escaping in PHP where the values are.

        var $panel = $('#caidel-answer-panel');
        var $panelBody = $panel.find('.caidel-panel__body');

        function closePanel() {
            $panel.removeClass('is-open').prop('hidden', true);
            $panelBody.empty();
        }

        $(document).on('click', '.caidel-answer-view', function (e) {
            e.preventDefault();

            var $detail = $('#' + $(this).data('detail'));

            if (!$detail.length) {
                return;
            }

            $panelBody.empty().append($detail.children().clone());
            $panel.prop('hidden', false).addClass('is-open');
        });

        $(document).on('click', '.caidel-panel__close', function (e) {
            e.preventDefault();
            closePanel();
        });

        $(document).on('keyup', function (e) {
            if (e.key === 'Escape' && $panel.hasClass('is-open')) {
                closePanel();
            }
        });


        // --- Dashboard: a choice applies itself, and a page on its way says so ---
        //
        // The period and "Shown by" apply as soon as they change; there is
        // nothing else to fill in, so a button to press afterwards only added
        // a step. Every filter and tab here is a full page load, and on a slow
        // host the old page stayed as it was long enough to look like the click
        // had done nothing, so the page dims and a bar runs along the top until
        // the next one arrives.

        var $dashboard = $('.caidel-wrap').has('.caidel-tabs');

        function markLoading() {
            $dashboard.addClass('is-loading');
        }

        $dashboard.on('change', 'select.caidel-autosubmit', function () {
            var form = this.form;
            markLoading();
            if (form.requestSubmit) {
                form.requestSubmit();
            } else {
                form.submit();
            }
        });

        $dashboard.on('submit', 'form[method="get"]', markLoading);

        $dashboard.on('click', 'a[href*="page=caidel"]', function (e) {
            if (e.isDefaultPrevented() || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || this.target === '_blank') {
                return;
            }
            markLoading();
        });

        // Coming back with the browser's Back button can restore the dimmed page.
        $(window).on('pageshow', function () {
            $dashboard.removeClass('is-loading');
        });

    });
})(jQuery);
