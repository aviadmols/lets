<?php

namespace App\Filament\Pages;

use App\Domain\Account\LoginCodeService;
use App\Domain\Brand\SafeSiteFetcher;
use App\Domain\Mail\SenderDomains;
use App\Domain\Mail\SendGrid\SendGridClient;
use App\Filament\Clusters\Settings as SettingsCluster;
use App\Filament\Concerns\ShopScopedScreen;
use App\Filament\Forms\Components\HtmlCodeEditor;
use App\Mail\LoginCodeMail;
use App\Mail\Support\LoginCodeMailer;
use App\Mail\Support\MailSettingsConfigurator;
use App\Mail\Support\MailTransport;
use App\Models\MerchantMailSettings;
use App\Models\Shop;
use App\Models\ShopSenderDomain;
use App\Support\DefaultEmailTemplates;
use App\Support\EmailPreviewRenderer;
use App\Support\Tenant;
use Filament\Actions\Action as HeaderAction;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Components\ViewField;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Settings → Email notifications (W9 Part A). A custom Filament Page (HasForms),
 * mounted strictly from MerchantMailSettings::current() — i.e. the row for
 * Tenant::current() only. It NEVER reads or writes another shop's row: current()
 * is keyed by Tenant::id() and the BelongsToShop global scope pins every query to
 * the bound shop; shop_id is guarded so a save can never re-key the row.
 *
 * Layout (docs/ux/50-settings.md "Mail"):
 *   - one collapsible Section per template (subject TextInput + body HtmlCodeEditor
 *     + the template's placeholder helper line + a Preview action + a "Restore
 *     default" action). A blank subject/body = "use the platform default".
 *   - a Reminders section (reminder_enabled + reminder_offset_hours).
 *   - a collapsed Advanced section: per-shop SMTP override + portal page URL.
 *   - a header "Send test email" action.
 *
 * Secrets-on-save: the SMTP password overwrites only when a new value is typed (an
 * empty field keeps the existing encrypted value) — mirrors the PayPlus-connection
 * "paste to replace" pattern. The merchant body is plain text the whole way;
 * substitution is strtr-only (TemplateRenderer) — Blade never touches it.
 */
class ManageMailSettings extends Page implements HasForms
{
    use InteractsWithForms;
    use ShopScopedScreen; // hidden + denied unless a tenant shop is bound (W2)

    // === CONSTANTS ===
    protected static ?string $navigationIcon = 'heroicon-o-envelope';

    protected static string $view = 'filament.pages.mail-settings';

    protected static ?string $slug = 'mail';

    /** Behind the one Settings item: in-page left index, URL /admin/settings/{slug}. */
    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 40;

    /** The six notification templates, in spec/UI order (drives the Sections). */
    public const TEMPLATES = MerchantMailSettings::TEMPLATES;

    /**
     * Reminder-offset choices (hours-before-charge), as value => label-key. Keeps
     * the offset a constrained Select, not free text.
     */
    public const REMINDER_OFFSETS = [24, 48, 72, 96, 168];

    /** SMTP encryption choices. */
    public const SMTP_ENCRYPTIONS = ['tls', 'ssl'];

    /** Form fields whose value is a secret → overwrite only when typed. */
    public const SECRET_FIELDS = ['smtp_password', 'login_code_resend_key'];

    /** Every Resend API key starts with this; anything else is a paste of the wrong thing. */
    public const RESEND_KEY_PREFIX = 're_';

    /** The sample code a test sign-in email carries — never a real one. */
    public const TEST_LOGIN_CODE = '123456';

    /** The sending-domain panel: DNS records, status, the three buttons. */
    public const SENDER_VIEW = 'filament.pages.partials.sender-domain';

    /**
     * The per-record DNS verdicts from the last check on THIS page view.
     *
     * Not persisted: a resolver answer is only true for the moment it was
     * fetched, and a stored one would show a merchant a tick beside a record
     * they deleted an hour ago.
     *
     * @var list<array<string, mixed>>
     */
    public array $senderRecords = [];

    /** @var array<string, mixed> the form state (statePath: data). */
    public array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return null; // the cluster index is flat
    }

    public static function getNavigationLabel(): string
    {
        return __('mail.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('mail.title');
    }

    /**
     * Hydrate the form from the CURRENT tenant's settings row. Secrets stay blank
     * (masked) — an empty smtp_password on save means "keep existing".
     */
    public function mount(): void
    {
        $settings = MerchantMailSettings::current();

        $state = [
            'email_locale' => $settings->emailLocale(),
            'emails_enabled' => $settings->emailsEnabled(),
            'login_code_while_paused' => (bool) $settings->login_code_while_paused,
            // The checkbox list states what IS sent — the question a merchant is
            // actually asking — while the column stores the inverse, so that an
            // email added next release arrives ON rather than silently muted.
            'enabled_templates' => $settings->enabledTemplates(),
            'owner_alert_emails' => $settings->ownerAlertRecipients(),
            'owner_alert_new_subscriber' => (bool) $settings->owner_alert_new_subscriber,
            'owner_alert_renewal' => (bool) $settings->owner_alert_renewal,
            'owner_alert_failed' => (bool) $settings->owner_alert_failed,
            'owner_alert_cancelled' => (bool) $settings->owner_alert_cancelled,
            'reminder_enabled' => (bool) $settings->reminder_enabled,
            'reminder_offset_hours' => (int) ($settings->reminder_offset_hours ?: MerchantMailSettings::DEFAULT_REMINDER_OFFSET_HOURS),
            'override_env_smtp' => (bool) $settings->override_env_smtp,
            'smtp_host' => $settings->smtp_host,
            'smtp_port' => $settings->smtp_port,
            'smtp_encryption' => $settings->smtp_encryption,
            'smtp_username' => $settings->smtp_username,
            'smtp_password' => null, // never re-shown
            'from_address' => $settings->from_address,
            'from_name' => $settings->from_name,
            'login_code_via_resend' => (bool) $settings->login_code_via_resend,
            'login_code_resend_key' => null, // never re-shown
            'login_code_from_address' => $settings->login_code_from_address,
            'login_code_from_name' => $settings->login_code_from_name,
            'portal_store_page_url' => $settings->portal_store_page_url,
            // The domain lives on its own row (a conversation with the provider,
            // not a setting); the field is pre-filled so a merchant re-opening
            // the screen sees what they asked for rather than an empty box.
            'sender_domain' => $this->senderDomain()?->domain,
        ];

        // Pre-fill with the copy that actually goes out, custom or default.
        //
        // A blank editor over a grey placeholder was the single biggest complaint
        // about this screen: a merchant who wanted to change one sentence had to
        // find the default HTML somewhere else and retype the whole thing.
        //
        // The trap this creates is real and is handled in save(): the screen runs
        // on "blank = inherit the default", so pre-filling naively would make the
        // first save store the default AS a custom override for every shop —
        // "Restore default" would stop meaning anything and nobody would ever
        // receive an improved default again. save() compares against the default
        // and stores null when they match.
        foreach (self::TEMPLATES as $template) {
            $state[$template.'_subject'] = $settings->customSubject($template)
                ?? $this->defaultSubject($template, $settings->emailLocale());
            if ($template === MerchantMailSettings::TEMPLATE_CARD_UPDATE) {
                $state['card_update_whatsapp'] = $settings->card_update_whatsapp;
            }

            $state[$template.'_body'] = $settings->customBody($template)
                ?? $this->defaultBody($template, $settings->emailLocale());
        }

        $this->form->fill($state);
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('data')
            ->schema([
                // First: whether anything below is sent at all.
                $this->switchesSection(),
                $this->ownerAlertsSection(),
                $this->localeSection(),
                $this->senderDomainSection(),
                Section::make(__('mail.edit.heading'))
                    ->description(__('mail.edit.intro'))
                    ->schema(array_map(fn (string $t): Section => $this->templateSection($t), self::TEMPLATES)),
                $this->remindersSection(),
                $this->loginCodeRelaySection(),
                $this->advancedSection(),
            ]);
    }

    /**
     * The sign-in code through the merchant's own Resend account — that one email
     * only. Every other email keeps the relay the rest of this screen chooses.
     */
    private function loginCodeRelaySection(): Section
    {
        return Section::make(__('mail.login_relay.heading'))
            ->description(__('mail.login_relay.intro'))
            ->collapsed(fn (): bool => ! ($this->data['login_code_via_resend'] ?? false))
            ->schema([
                Toggle::make('login_code_via_resend')
                    ->label(__('mail.login_relay.enabled'))
                    ->live()
                    ->columnSpanFull(),

                Grid::make()
                    ->visible(fn (Get $get): bool => (bool) $get('login_code_via_resend'))
                    ->schema([
                        TextInput::make('login_code_resend_key')
                            ->label(__('mail.login_relay.key'))
                            ->helperText(__('mail.login_relay.key_hint'))
                            ->password()
                            ->revealable()
                            ->placeholder($this->loginRelayKeyHint())
                            ->autocomplete(false)
                            ->columnSpanFull(),
                        TextInput::make('login_code_from_address')
                            ->label(__('mail.login_relay.from_address'))
                            ->helperText(__('mail.login_relay.from_address_hint'))
                            ->email(),
                        TextInput::make('login_code_from_name')
                            ->label(__('mail.login_relay.from_name'))
                            ->maxLength(120),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * The language the shop's CUSTOMERS read.
     *
     * It sits at the top, above the templates, because it changes what every one
     * of them says: switching it re-fills the editors with the default copy in
     * the new language for the templates the merchant has not customised.
     */
    private function localeSection(): Section
    {
        return Section::make(__('mail.locale.heading'))
            ->schema([
                ToggleButtons::make('email_locale')
                    ->label(__('mail.locale.label'))
                    ->helperText(__('mail.locale.help'))
                    ->options($this->localeOptions())
                    ->inline()
                    ->live()
                    ->afterStateUpdated(fn (?string $state) => $this->relocaliseDefaults((string) $state)),
            ]);
    }

    /**
     * One collapsible Section per template.
     *
     * The header does the work: what triggers this email, whether it is still the
     * default, and Preview — all reachable WITHOUT expanding, because the previous
     * version buried the preview action inside a collapsed section and merchants
     * reported the button as missing.
     */
    /**
     * The shop's own sending domain, on the platform's provider account.
     *
     * The merchant's whole job here is three CNAMEs, so the section is written
     * as instructions rather than as fields: type the domain, publish what it
     * gives you, press the button that says whether they are live. The DNS
     * table lives in its own view because it is a table, and because a merchant
     * copying values needs them selectable rather than squeezed into helper
     * text.
     */
    private function senderDomainSection(): Section
    {
        return Section::make(__('mail.sender.heading'))
            ->description(__('mail.sender.intro'))
            ->collapsible()
            ->schema([
                Placeholder::make('sender_unavailable')
                    ->hiddenLabel()
                    ->content(__('mail.sender.platform_off'))
                    ->visible(fn (): bool => ! SendGridClient::configured()),

                TextInput::make('sender_domain')
                    ->label(__('mail.sender.domain'))
                    ->helperText(__('mail.sender.domain_help'))
                    ->placeholder('example.co.il')
                    ->maxLength(ShopSenderDomain::MAX_DOMAIN)
                    ->extraInputAttributes(['dir' => 'ltr'])
                    ->visible(fn (): bool => SendGridClient::configured()),

                ViewField::make('sender_state')
                    ->hiddenLabel()
                    ->view(self::SENDER_VIEW)
                    ->visible(fn (): bool => SendGridClient::configured())
                    ->columnSpanFull(),
            ]);
    }

    private function templateSection(string $template): Section
    {
        return Section::make(__('mail.template.'.$template))
            ->description(__('mail.trigger.'.$template))
            ->collapsible()
            ->collapsed()
            ->compact()
            ->headerActions([
                Action::make($template.'_state')
                    ->label(fn (): string => $this->isCustomised($template)
                        ? __('mail.state.custom')
                        : __('mail.state.default'))
                    ->badge()
                    ->color(fn (): string => $this->isCustomised($template) ? 'warning' : 'gray')
                    ->disabled(),

                Action::make($template.'_preview')
                    ->label(__('mail.actions.preview'))
                    ->icon('heroicon-m-eye')
                    ->color('gray')
                    ->link()
                    ->modalHeading(__('mail.preview.heading'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('mail.preview.close'))
                    ->modalContent(fn (): View => $this->previewModal($template))
                    // Modal width so the iframe preview has room.
                    ->modalWidth('3xl'),
            ])
            ->schema([
                TextInput::make($template.'_subject')
                    ->label(__('mail.field.subject'))
                    ->helperText(__('mail.field.subject_hint'))
                    ->placeholder(fn (): string => $this->defaultSubject($template, $this->currentLocale()))
                    ->maxLength(255),

                // Placeholder helper line: the exact tokens this template supports.
                Placeholder::make($template.'_placeholders')
                    ->label(__('mail.field.placeholders'))
                    ->content(new HtmlString($this->placeholderChips($template))),

                HtmlCodeEditor::make($template.'_body')
                    ->label(__('mail.field.body'))
                    ->helperText(__('mail.field.body_hint')),

                /*
                 * THE WHATSAPP LINE, on the card-update template only — it is the
                 * one message a merchant also sends by hand, from the
                 * subscription screen, when a phone call is faster than an email.
                 *
                 * Same placeholders, same strtr substitution, same "blank means
                 * use ours" rule as the body above it. Left empty, the shipped
                 * wording is used, which is how the copy keeps improving for
                 * every shop that never opened this field.
                 */
                Textarea::make('card_update_whatsapp')
                    ->label(__('mail.field.whatsapp'))
                    ->helperText(__('mail.field.whatsapp_hint'))
                    ->placeholder(fn (): string => (string) __('card_update.share.default_message'))
                    ->rows(3)
                    ->maxLength(MerchantMailSettings::MAX_WHATSAPP_LENGTH)
                    ->visible(fn (): bool => $template === MerchantMailSettings::TEMPLATE_CARD_UPDATE),

                Actions::make([
                    Action::make($template.'_restore')
                        ->label(__('mail.actions.reset'))
                        ->icon('heroicon-m-arrow-uturn-left')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading(__('mail.reset.heading'))
                        ->modalDescription(__('mail.reset.body'))
                        ->action(fn () => $this->restoreDefault($template)),
                ]),
            ]);
    }

    /**
     * WHICH EMAILS GO OUT — the master tap and the per-email list.
     *
     * First on the screen, above the templates, because it decides whether any of
     * the editing below matters at all. Two levels on purpose: the list is for
     * "not that one", the tap is for "none of them", and a merchant reaching for
     * the second one usually wants it for a reason they can state (a migration, a
     * test store, a store on hold) and wants it reversible in one click.
     *
     * The copy carries the two things this screen must not let a merchant discover
     * later: their customers' INVOICES are not affected (the invoicing provider
     * sends those, on its own setting), and the sign-in code IS — a closed tap
     * means nobody can get into the customer area by email.
     */
    private function switchesSection(): Section
    {
        $settings = MerchantMailSettings::current();
        $pausedAt = $settings->emails_paused_at;

        return Section::make(__('mail.switches.heading'))
            ->description(__('mail.switches.intro'))
            ->schema([
                Toggle::make('emails_enabled')
                    ->label(__('mail.switches.master'))
                    ->helperText(__('mail.switches.master_help'))
                    ->columnSpanFull(),

                // Only while it is OFF, and it names the DATE — "since when has
                // nobody been emailed?" is the question a merchant comes back
                // with, and a toggle alone cannot answer it.
                Placeholder::make('emails_paused_notice')
                    ->label(__('mail.switches.paused_heading'))
                    ->content(__('mail.switches.paused_body', [
                        'since' => $pausedAt?->format('d M Y H:i') ?? '—',
                    ]))
                    ->visible(fn (Get $get): bool => ! (bool) $get('emails_enabled') && $pausedAt !== null)
                    ->columnSpanFull(),

                // The one door a closed tap may leave open. Shown only while the
                // tap is closed — with it open, the code goes out anyway.
                Toggle::make('login_code_while_paused')
                    ->label(__('mail.switches.login_code_while_paused'))
                    ->helperText(__('mail.switches.login_code_while_paused_help'))
                    ->visible(fn (Get $get): bool => ! (bool) $get('emails_enabled'))
                    ->columnSpanFull(),

                CheckboxList::make('enabled_templates')
                    ->label(__('mail.switches.per_email'))
                    ->helperText(__('mail.switches.per_email_help'))
                    ->options(fn (): array => collect(MerchantMailSettings::SWITCHABLE_TEMPLATES)
                        ->mapWithKeys(fn (string $t): array => [$t => __('mail.template.'.$t)])
                        ->all())
                    ->descriptions(fn (): array => collect(MerchantMailSettings::SWITCHABLE_TEMPLATES)
                        ->mapWithKeys(fn (string $t): array => [$t => __('mail.trigger.'.$t)])
                        ->all())
                    ->bulkToggleable()
                    ->columns(2)
                    // Greyed out while the tap is closed: the list cannot mean
                    // anything then, and leaving it live invites a merchant to
                    // tick boxes that change nothing.
                    ->disabled(fn (Get $get): bool => ! (bool) $get('emails_enabled'))
                    ->columnSpanFull(),

                // The two exclusions, in words, where the decision is made.
                Placeholder::make('emails_not_affected')
                    ->label(__('mail.switches.excluded_heading'))
                    ->content(new HtmlString(e(__('mail.switches.excluded_body'))))
                    ->columnSpanFull(),
            ])
            ->columns(1);
    }

    /**
     * Write the two switches.
     *
     * The list arrives as what IS enabled and is stored as its INVERSE — see the
     * column's own docblock for why. `emails_paused_at` is stamped on the way down
     * and kept on the way up until the next pause, exactly like
     * `charging_paused_at` on the billing settings.
     *
     * @param  array<string, mixed>  $input
     */
    private function applyEmailSwitches(MerchantMailSettings $settings, array $input): void
    {
        $wanted = (bool) ($input['emails_enabled'] ?? MerchantMailSettings::DEFAULT_EMAILS_ENABLED);
        $was = $settings->emailsEnabled();

        $settings->emails_enabled = $wanted;
        // The toggle is only on screen while the tap is closed, and a hidden
        // field is not in the state — absent means "unchanged", not "off".
        if (array_key_exists('login_code_while_paused', $input)) {
            $settings->login_code_while_paused = (bool) $input['login_code_while_paused'];
        }

        if ($was !== $wanted) {
            $settings->emails_paused_at = $wanted ? $settings->emails_paused_at : now();
        }

        $enabled = array_values(array_filter(
            array_map(
                static fn ($v): string => is_string($v) ? $v : '',
                (array) ($input['enabled_templates'] ?? []),
            ),
            static fn (string $v): bool => in_array($v, MerchantMailSettings::SWITCHABLE_TEMPLATES, true),
        ));

        $settings->disabled_templates = array_values(array_filter(
            MerchantMailSettings::SWITCHABLE_TEMPLATES,
            static fn (string $template): bool => ! in_array($template, $enabled, true),
        ));
    }

    /**
     * ALERTS TO YOU — the store owner's own emails (SendOwnerChargeAlert): who gets them,
     * and for which events. Not a customer email, so no template editor.
     */
    private function ownerAlertsSection(): Section
    {
        return Section::make(__('owner_alert.settings.heading'))
            ->description(__('owner_alert.settings.intro'))
            ->schema([
                TagsInput::make('owner_alert_emails')
                    ->label(__('owner_alert.settings.emails'))
                    ->helperText(__('owner_alert.settings.emails_help'))
                    ->placeholder('name@example.com')
                    ->nestedRecursiveRules(['email'])
                    ->rules(['array', 'max:'.MerchantMailSettings::MAX_OWNER_ALERT_EMAILS])
                    ->columnSpanFull(),
                Toggle::make('owner_alert_new_subscriber')
                    ->label(__('owner_alert.settings.new_subscriber'))
                    ->helperText(__('owner_alert.settings.new_subscriber_help')),
                Toggle::make('owner_alert_renewal')
                    ->label(__('owner_alert.settings.renewal'))
                    ->helperText(__('owner_alert.settings.renewal_help')),
                Toggle::make('owner_alert_failed')
                    ->label(__('owner_alert.settings.failed'))
                    ->helperText(__('owner_alert.settings.failed_help')),
                Toggle::make('owner_alert_cancelled')
                    ->label(__('owner_alert.settings.cancelled'))
                    ->helperText(__('owner_alert.settings.cancelled_help')),
                Placeholder::make('owner_alert_needs_email')
                    ->hiddenLabel()
                    ->content(__('owner_alert.settings.needs_email'))
                    ->visible(fn (Get $get): bool => collect(MerchantMailSettings::OWNER_ALERT_COLUMNS)->contains(fn (string $c): bool => (bool) $get($c))
                        && array_filter((array) $get('owner_alert_emails')) === [])
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    /**
     * Write the owner alerts. The locale is the admin language of whoever saves: the
     * owner reads these, not the customers.
     *
     * @param  array<string, mixed>  $input
     */
    private function applyOwnerAlerts(MerchantMailSettings $settings, array $input): void
    {
        $emails = array_map(static fn ($v): string => strtolower(trim(is_string($v) ? $v : '')), (array) ($input['owner_alert_emails'] ?? []));
        $emails = array_values(array_unique(array_filter($emails, static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false)));

        $settings->owner_alert_emails = array_slice($emails, 0, MerchantMailSettings::MAX_OWNER_ALERT_EMAILS);
        foreach (MerchantMailSettings::OWNER_ALERT_COLUMNS as $column) {
            $settings->{$column} = (bool) ($input[$column] ?? false);
        }
        $settings->owner_alert_locale = $this->oneOfLocale(app()->getLocale());
    }

    /** Reminders behaviour (DispatchRemindersCommand reads these). */
    private function remindersSection(): Section
    {
        return Section::make(__('mail.reminder.heading'))
            ->schema([
                Toggle::make('reminder_enabled')
                    ->label(__('mail.reminder.enabled')),
                Select::make('reminder_offset_hours')
                    ->label(__('mail.reminder.offset_hours'))
                    ->helperText(__('mail.reminder.offset_help'))
                    ->options($this->reminderOffsetOptions())
                    ->native(false)
                    ->visible(fn (Get $get): bool => (bool) $get('reminder_enabled')),
            ])
            ->columns(2);
    }

    /**
     * Advanced — per-shop SMTP override + the portal landing URL.
     *
     * Behind its own boundary and collapsed, so the screen opens on the thing
     * merchants actually came for. Almost nobody needs their own mail server, and
     * an SMTP form at the top of the page reads as a prerequisite.
     */
    private function advancedSection(): Section
    {
        return Section::make(__('mail.edit.advanced'))
            ->description(__('mail.edit.advanced_intro'))
            ->collapsed()
            ->schema([
                Placeholder::make('smtp_intro')
                    ->label(__('mail.smtp.heading'))
                    ->content(__('mail.smtp.intro'))
                    ->columnSpanFull(),
                Toggle::make('override_env_smtp')
                    ->label(__('mail.smtp.override'))
                    ->live()
                    ->columnSpanFull(),

                Grid::make()
                    ->visible(fn (Get $get): bool => (bool) $get('override_env_smtp'))
                    ->schema([
                        TextInput::make('smtp_host')->label(__('mail.smtp.host'))->maxLength(253),
                        TextInput::make('smtp_port')
                            ->label(__('mail.smtp.port'))
                            ->numeric()
                            ->in(SafeSiteFetcher::SMTP_PORTS)
                            ->validationMessages(['in' => __('mail.smtp.port_refused', ['ports' => implode(', ', SafeSiteFetcher::SMTP_PORTS)])]),
                        Select::make('smtp_encryption')
                            ->label(__('mail.smtp.encryption'))
                            ->options($this->encryptionOptions())
                            ->native(false),
                        TextInput::make('smtp_username')->label(__('mail.smtp.username'))->autocomplete(false),
                        TextInput::make('smtp_password')
                            ->label(__('mail.smtp.password'))
                            ->helperText(__('mail.smtp.password_hint'))
                            ->password()
                            ->revealable()
                            ->placeholder($this->secretMaskHint())
                            ->autocomplete(false),
                        TextInput::make('from_address')->label(__('mail.smtp.from_address'))->email(),
                        TextInput::make('from_name')->label(__('mail.smtp.from_name')),
                    ])
                    ->columns(3),

                TextInput::make('portal_store_page_url')
                    ->label(__('mail.portal.store_page_url'))
                    ->helperText(__('mail.portal.store_page_help'))
                    ->url()
                    ->columnSpanFull(),
            ]);
    }

    /** Header actions: "Send test email" (sends a sample to the current admin). */
    protected function getHeaderActions(): array
    {
        return [
            HeaderAction::make('sendTest')
                ->label(__('mail.actions.send_test'))
                ->icon('heroicon-o-paper-airplane')
                ->form([
                    Select::make('template')
                        ->label(__('mail.test.template'))
                        ->options($this->templateOptions())
                        ->default(self::TEMPLATES[0])
                        ->native(false)
                        ->required(),
                    TextInput::make('recipient')
                        ->label(__('mail.test.recipient'))
                        ->email()
                        ->default(fn (): ?string => auth()->user()?->email)
                        ->required(),
                ])
                ->action(fn (array $data) => $this->sendTest($data['template'], $data['recipient'])),
            HeaderAction::make('sendTestLoginCode')
                ->label(__('mail.login_relay.send_test'))
                ->icon('heroicon-o-key')
                ->color('gray')
                ->form([
                    TextInput::make('recipient')
                        ->label(__('mail.test.recipient'))
                        ->email()
                        ->default(fn (): ?string => auth()->user()?->email)
                        ->required(),
                ])
                ->action(fn (array $data) => $this->sendTestLoginCode($data['recipient'])),
        ];
    }

    // === Actions ===

    /**
     * Persist the form into the CURRENT tenant's settings row. Tenant-safe:
     * MerchantMailSettings::current() is keyed by Tenant::id() and shop_id is
     * guarded, so the write can only ever touch this shop's row. The smtp_password
     * is written ONLY when a new value was typed (blank keeps the encrypted value).
     */
    public function save(): void
    {
        if (! Tenant::check()) {
            return;
        }

        $input = $this->form->getState();
        $settings = MerchantMailSettings::current();

        $locale = $this->oneOfLocale($input['email_locale'] ?? null);
        $settings->email_locale = $locale;

        // Per-template subject/body: blank OR byte-identical to the default both
        // normalise to null.
        //
        // The comparison is what makes pre-filling the editors safe. Without it,
        // the first save on this screen would turn every shop into a "customised"
        // one — freezing today's wording forever, making "Restore default" a
        // no-op, and cutting them off from any improvement we ship later.
        foreach (self::TEMPLATES as $template) {
            $settings->{$template.'_subject'} = $this->customOrNull(
                $input[$template.'_subject'] ?? null,
                $this->defaultSubject($template, $locale),
            );
            if ($template === MerchantMailSettings::TEMPLATE_CARD_UPDATE) {
                $settings->card_update_whatsapp = $this->customOrNull(
                    $input['card_update_whatsapp'] ?? null,
                    (string) __('card_update.share.default_message'),
                );
            }

            $settings->{$template.'_body'} = $this->customOrNull(
                $input[$template.'_body'] ?? null,
                $this->defaultBody($template, $locale),
            );
        }

        $this->applyEmailSwitches($settings, $input);
        $this->applyOwnerAlerts($settings, $input);

        $settings->reminder_enabled = (bool) ($input['reminder_enabled'] ?? false);
        $settings->reminder_offset_hours = (int) ($input['reminder_offset_hours'] ?? MerchantMailSettings::DEFAULT_REMINDER_OFFSET_HOURS);

        $settings->override_env_smtp = (bool) ($input['override_env_smtp'] ?? false);
        $settings->smtp_host = $this->blankToNull($input['smtp_host'] ?? null);
        $settings->smtp_port = ($input['smtp_port'] ?? null) !== null && $input['smtp_port'] !== ''
            ? (int) $input['smtp_port']
            : null;
        $settings->smtp_encryption = $this->blankToNull($input['smtp_encryption'] ?? null);
        $settings->smtp_username = $this->blankToNull($input['smtp_username'] ?? null);
        $settings->from_address = $this->blankToNull($input['from_address'] ?? null);
        $settings->from_name = $this->blankToNull($input['from_name'] ?? null);
        $settings->portal_store_page_url = $this->blankToNull($input['portal_store_page_url'] ?? null);

        // Secret: overwrite only when a new value was typed (mirrors PayPlus creds).
        if (! empty($input['smtp_password'])) {
            $settings->smtp_password = $input['smtp_password'];
        }

        $this->applyLoginCodeRelay($settings, $input);

        // The relay's address must be one the outbound walls allow — refused at
        // save, so the merchant hears it here and not as silent platform delivery.
        if ($settings->override_env_smtp && $settings->smtp_host !== null
            && MailTransport::merchantRelayRefusal($settings) !== null) {
            throw ValidationException::withMessages([
                'data.smtp_host' => __('mail.smtp.host_refused'),
            ]);
        }

        $settings->save();

        $this->mount(); // re-mask the secret field
        Notification::make()->title(__('mail.saved'))->success()->send();
    }

    /**
     * The sign-in code's Resend relay, from the form. The key is written only
     * when a new one was typed (blank keeps the stored one), and switching it on
     * without a key or a From is refused HERE — saved half-configured, the code
     * would silently fall back to the regular relay and the merchant would never
     * know their Resend account was not in use.
     *
     * @param  array<string, mixed>  $input
     */
    private function applyLoginCodeRelay(MerchantMailSettings $settings, array $input): void
    {
        $settings->login_code_via_resend = (bool) ($input['login_code_via_resend'] ?? false);
        $settings->login_code_from_address = $this->blankToNull($input['login_code_from_address'] ?? null);
        $settings->login_code_from_name = $this->blankToNull($input['login_code_from_name'] ?? null);

        $typed = $this->blankToNull($input['login_code_resend_key'] ?? null);
        if ($typed !== null) {
            $settings->login_code_resend_key = $typed;
        }

        if (! $settings->login_code_via_resend) {
            return;
        }

        $errors = [];

        if (trim((string) $settings->login_code_resend_key) === '') {
            $errors['data.login_code_resend_key'] = __('mail.login_relay.key_required');
        } elseif ($typed !== null && ! str_starts_with($typed, self::RESEND_KEY_PREFIX)) {
            $errors['data.login_code_resend_key'] = __('mail.login_relay.key_invalid');
        }

        if ($settings->login_code_from_address === null) {
            $errors['data.login_code_from_address'] = __('mail.login_relay.from_required');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** "Restore default" — clear a template's custom subject + body so the default is used. */
    // === The sending domain ===

    /** The shop's row, or null — read by the panel and by the actions below. */
    public function senderDomain(): ?ShopSenderDomain
    {
        $shop = Tenant::current();

        return $shop instanceof Shop ? ShopSenderDomain::forShop((int) $shop->getKey()) : null;
    }

    /**
     * The records to show, each with whether it resolves RIGHT NOW.
     *
     * After a check, the check's own verdicts. Otherwise the stored records
     * with no verdict at all — better an honest blank than a tick this page
     * view did not earn.
     *
     * @return list<array<string, mixed>>
     */
    public function senderRecordRows(): array
    {
        if ($this->senderRecords !== []) {
            return $this->senderRecords;
        }

        return array_map(
            static fn (array $record): array => $record + ['resolved' => null],
            $this->senderDomain()?->dnsRecords() ?? [],
        );
    }

    /** Ask the provider to authenticate the typed domain. */
    public function requestSenderDomain(): void
    {
        $shop = Tenant::current();
        if (! $shop instanceof Shop) {
            return;
        }

        $result = app(SenderDomains::class)->request($shop, (string) ($this->form->getState()['sender_domain'] ?? ''));

        $this->senderRecords = [];
        $this->report($result, __('mail.sender.requested'));
    }

    /**
     * Check the DNS. Both readings are kept: the provider's verdict decides,
     * and our own resolver read is what names the record still missing.
     */
    public function checkSenderDomain(): void
    {
        $shop = Tenant::current();
        if (! $shop instanceof Shop) {
            return;
        }

        $result = app(SenderDomains::class)->check($shop);
        $this->senderRecords = $result['records'] ?? [];

        $this->report($result, __('mail.sender.verified_now'));
    }

    /** Stop sending as this domain and give it back to the provider. */
    public function removeSenderDomain(): void
    {
        $shop = Tenant::current();
        if (! $shop instanceof Shop) {
            return;
        }

        $result = app(SenderDomains::class)->remove($shop);

        $this->senderRecords = [];
        $this->data['sender_domain'] = null;
        $this->report($result, __('mail.sender.removed'));
    }

    /** @param array{ok: bool, reason: ?string} $result */
    private function report(array $result, string $success): void
    {
        if ($result['ok']) {
            Notification::make()->success()->title($success)->send();

            return;
        }

        Notification::make()
            ->warning()
            ->title(__('mail.sender.reason.'.($result['reason'] ?? SenderDomains::REASON_PROVIDER_UNREACHABLE)))
            ->persistent()
            ->send();
    }

    public function restoreDefault(string $template): void
    {
        if (! in_array($template, self::TEMPLATES, true) || ! Tenant::check()) {
            return;
        }

        $settings = MerchantMailSettings::current();
        $settings->{$template.'_subject'} = null;
        $settings->{$template.'_body'} = null;
        $settings->save();

        // Put the DEFAULT back in the editors, not a blank. The merchant asked to
        // see the default copy again; an empty box would read as "we deleted it".
        $locale = $settings->emailLocale();
        $this->data[$template.'_subject'] = $this->defaultSubject($template, $locale);
        $this->data[$template.'_body'] = $this->defaultBody($template, $locale);

        Notification::make()->title(__('mail.reset_done'))->success()->send();
    }

    /**
     * Switching the customer language re-fills the editors that are still showing
     * the default — in the new language.
     *
     * A template the merchant has actually customised keeps their words: they
     * wrote them, and silently replacing them because a language toggle moved
     * would be the worst thing this screen could do.
     */
    public function relocaliseDefaults(string $locale): void
    {
        $locale = $this->oneOfLocale($locale);
        $settings = MerchantMailSettings::current();

        foreach (self::TEMPLATES as $template) {
            if ($settings->customBody($template) === null) {
                $this->data[$template.'_body'] = $this->defaultBody($template, $locale);
            }
            if ($settings->customSubject($template) === null) {
                $this->data[$template.'_subject'] = $this->defaultSubject($template, $locale);
            }
        }
    }

    /**
     * Send a SAMPLE of the chosen template to a recipient. Uses the SAME strtr
     * preview path as production (EmailPreviewRenderer → TemplateRenderer) fed
     * sample vars, so the test mirrors the merchant's custom copy (or the default)
     * exactly. The per-shop SMTP override is applied first (no-op when off) so the
     * test goes out via the merchant's own mailbox when configured — tenant-safe:
     * keyed by Tenant::current(), never another shop.
     */
    public function sendTest(string $template, string $recipient): void
    {
        $shop = Tenant::current();
        if ($shop === null || ! in_array($template, self::TEMPLATES, true)) {
            return;
        }

        // Preview the merchant's UNSAVED edits when present, else the saved row.
        $settings = MerchantMailSettings::current();
        $preview = EmailPreviewRenderer::preview($template, $this->liveSettingsFor($template, $settings));

        // Name the relay BEFORE sending, so both toasts can say where the mail
        // went. A green toast that does not name its transport is how "sent"
        // and "written to a logfile" become indistinguishable — and how a
        // support thread starts with no facts at all.
        // A merchant relay the outbound walls refuse is never connected to — say
        // so, rather than quietly testing through the platform's relay instead.
        if ($settings->override_env_smtp && $settings->smtp_host
            && MailTransport::merchantRelayRefusal($settings) !== null) {
            Notification::make()->title(__('mail.smtp.host_refused'))->danger()->persistent()->send();

            return;
        }

        $chosen = MailTransport::for($shop);
        $relay = $chosen !== null
            ? (string) ($chosen['config']['host'] ?? config('mail.default'))
            : (string) config('mail.default');

        try {
            MailSettingsConfigurator::apply($shop); // per-shop SMTP (no-op when off)

            $from = ($settings->override_env_smtp && $settings->from_address)
                ? new Address($settings->from_address, $settings->from_name ?: $shop->name)
                : null;

            $sent = Mail::html($preview['html'], function ($message) use ($recipient, $preview, $from): void {
                $message->to($recipient)->subject($preview['subject']);
                if ($from !== null) {
                    $message->from($from->address, $from->name);
                }
            });

            Log::info('mail.test.sent', [
                'shop_id' => (int) $shop->getKey(),
                'template' => $template,
                'relay' => $relay,
                'message_id' => $sent?->getMessageId(),
            ]);

            Notification::make()
                ->title(__('mail.test.sent', ['email' => $recipient]))
                ->body(__('mail.test.sent_via', ['relay' => $relay]))
                ->success()
                ->send();
        } catch (Throwable $e) {
            // The SMTP reply IS the diagnosis ("535 auth failed", "554 address
            // not verified") — the class name alone hides it from the one person
            // looking at the screen. And it goes to the log too: a merchant
            // reporting "nothing arrives" must leave a server-side trace.
            Log::error('mail.test.failed', [
                'shop_id' => (int) $shop->getKey(),
                'template' => $template,
                'relay' => $relay,
                'error' => $e->getMessage(),
            ]);

            Notification::make()
                ->title(__('mail.test.failed', ['reason' => class_basename($e)]))
                ->body(mb_substr($e->getMessage(), 0, 300))
                ->danger()
                ->persistent()
                ->send();
        }
    }

    /**
     * A sign-in email with a sample code, sent EXACTLY the way a real one goes —
     * the same mailable, the same mailer (LoginCodeMailer), so a green toast here
     * means the shopper's code will leave the same way. Uses the SAVED settings:
     * the relay is chosen from the row, so unsaved edits are not what is tested.
     */
    public function sendTestLoginCode(string $recipient): void
    {
        $shop = Tenant::current();
        if ($shop === null) {
            return;
        }

        $relay = LoginCodeMailer::relayName($shop);

        try {
            LoginCodeMailer::for($shop)->to($recipient)->send(new LoginCodeMail($shop, self::TEST_LOGIN_CODE, LoginCodeService::TTL_MINUTES));

            Log::info('mail.test_login_code.sent', ['shop_id' => (int) $shop->getKey(), 'relay' => $relay]);

            Notification::make()
                ->title(__('mail.test.sent', ['email' => $recipient]))
                ->body(__('mail.test.sent_via', ['relay' => $relay]))
                ->success()
                ->send();
        } catch (Throwable $e) {
            // The relay's reply IS the diagnosis ("535 Invalid API key", "450
            // domain not verified") — show it, and leave a server-side trace.
            Log::error('mail.test_login_code.failed', [
                'shop_id' => (int) $shop->getKey(),
                'relay' => $relay,
                'error' => $e->getMessage(),
            ]);

            Notification::make()
                ->title(__('mail.test.failed', ['reason' => class_basename($e)]))
                ->body(mb_substr($e->getMessage(), 0, 300))
                ->danger()
                ->persistent()
                ->send();
        }
    }

    // === Preview ===

    /**
     * The Preview modal body: the rendered subject + an isolated iframe whose
     * srcdoc carries the htmlspecialchars-escaped preview HTML (so the email markup
     * is shown, never executed inside the admin origin). The merchant's CURRENT
     * (live, unsaved) custom copy is previewed when present, else the default.
     */
    public function previewModal(string $template): View
    {
        $settings = MerchantMailSettings::current();
        $preview = EmailPreviewRenderer::preview($template, $this->liveSettingsFor($template, $settings));

        return view('filament.pages.partials.mail-preview', [
            'subject' => $preview['subject'],
            'html' => $preview['html'],
            'isCustom' => $preview['is_custom'],
        ]);
    }

    // === Options / display helpers (no aggregation) ===

    /** @return array<int, string> hour-offset => human label */
    private function reminderOffsetOptions(): array
    {
        $options = [];
        foreach (self::REMINDER_OFFSETS as $hours) {
            $options[$hours] = __('mail.reminder.offset_option', ['hours' => $hours]);
        }

        return $options;
    }

    /** @return array<string, string> */
    private function encryptionOptions(): array
    {
        $options = [];
        foreach (self::SMTP_ENCRYPTIONS as $enc) {
            $options[$enc] = __('mail.smtp.encryption_'.$enc);
        }

        return $options;
    }

    /** @return array<string, string> template-key => human label (for the test picker) */
    private function templateOptions(): array
    {
        $options = [];
        foreach (self::TEMPLATES as $template) {
            $options[$template] = __('mail.template.'.$template);
        }

        return $options;
    }

    /** Render the template's placeholders as inline-CSS-free token chips. */
    private function placeholderChips(string $template): string
    {
        $chips = array_map(
            static fn (string $token): string => '<code class="rc-token">{'.e($token).'}</code>',
            DefaultEmailTemplates::placeholders($template),
        );

        return '<div class="rc-token-row">'.implode('', $chips).'</div>';
    }

    /** Show a "paste to replace" hint when an SMTP password is already stored. */
    private function secretMaskHint(): ?string
    {
        return MerchantMailSettings::current()->smtp_password
            ? __('mail.smtp.password_saved')
            : null;
    }

    /** Show a "paste to replace" hint when a Resend key is already stored. */
    private function loginRelayKeyHint(): ?string
    {
        return MerchantMailSettings::current()->login_code_resend_key
            ? __('mail.smtp.password_saved')
            : null;
    }

    /** Empty string → null (a blank field means "use the default" / "unset"). */
    private function blankToNull(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        return ($value === null || $value === '') ? null : (string) $value;
    }

    /**
     * A custom value, or null when the merchant is still on the default.
     *
     * Blank means default (the original contract). Identical-to-the-default also
     * means default — that is what keeps "Restore default" meaningful and keeps
     * every unedited shop inheriting improvements. Whitespace is normalised
     * before comparing so a stray trailing newline from the editor does not
     * silently promote a shop to "customised".
     */
    private function customOrNull(mixed $value, string $default): ?string
    {
        $value = $this->blankToNull($value);

        if ($value === null) {
            return null;
        }

        return $this->normalise($value) === $this->normalise($default) ? null : $value;
    }

    private function normalise(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /** Has this merchant actually written their own copy for this template? */
    public function isCustomised(string $template): bool
    {
        $locale = $this->currentLocale();

        return $this->customOrNull($this->data[$template.'_body'] ?? null, $this->defaultBody($template, $locale)) !== null
            || $this->customOrNull($this->data[$template.'_subject'] ?? null, $this->defaultSubject($template, $locale)) !== null;
    }

    /** The locale the form is currently set to (not the admin's own language). */
    public function currentLocale(): string
    {
        return $this->oneOfLocale($this->data['email_locale'] ?? null);
    }

    private function oneOfLocale(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';

        return in_array($value, DefaultEmailTemplates::LOCALES, true)
            ? $value
            : DefaultEmailTemplates::LOCALE_HE;
    }

    /** @return array<string, string> */
    private function localeOptions(): array
    {
        $options = [];
        foreach (DefaultEmailTemplates::LOCALES as $locale) {
            $options[$locale] = __('mail.locale.'.$locale);
        }

        return $options;
    }

    /** The platform default subject, resolved in the CUSTOMER's language. */
    private function defaultSubject(string $template, string $locale): string
    {
        return $this->inLocale($locale, static fn (): string => DefaultEmailTemplates::subject($template));
    }

    /** The platform default body, resolved in the CUSTOMER's language. */
    private function defaultBody(string $template, string $locale): string
    {
        return $this->inLocale($locale, static fn (): string => DefaultEmailTemplates::body($template));
    }

    private function inLocale(string $locale, callable $callback): string
    {
        $previous = app()->getLocale();

        try {
            app()->setLocale($locale);

            return (string) $callback();
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * A settings model carrying the merchant's LIVE (unsaved) subject/body for the
     * template being previewed/tested, so Preview + Send-test reflect the in-form
     * edits — not only what is persisted. Falls back to the saved values. This is
     * an in-memory clone; it is never saved.
     */
    private function liveSettingsFor(string $template, MerchantMailSettings $saved): MerchantMailSettings
    {
        $locale = $this->currentLocale();

        $clone = clone $saved;
        // The form's language, not the saved one: a merchant who has just flipped
        // the switch is previewing what that switch does.
        $clone->email_locale = $locale;
        // customOrNull, not blankToNull: an editor still showing the default must
        // preview as the DEFAULT, so the "showing your custom template" note in
        // the modal stays truthful.
        $clone->{$template.'_subject'} = $this->customOrNull(
            $this->data[$template.'_subject'] ?? $saved->{$template.'_subject'},
            $this->defaultSubject($template, $locale),
        );
        $clone->{$template.'_body'} = $this->customOrNull(
            $this->data[$template.'_body'] ?? $saved->{$template.'_body'},
            $this->defaultBody($template, $locale),
        );

        return $clone;
    }
}
