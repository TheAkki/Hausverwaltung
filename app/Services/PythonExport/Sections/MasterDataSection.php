<?php

namespace App\Services\PythonExport\Sections;

use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\Tenant;
use App\Models\TenantDocument;
use App\Services\PythonExport\ExportFiles;
use App\Services\PythonExport\VariableRegistry;

/**
 * Stammdaten je Gruppe: Mieter mit Dokumenten, Rechnungssteller mit Kundenaccounts,
 * eigene Kategorien und Abrechnungsvorlagen mit ihren Bildern.
 */
final class MasterDataSection extends Section
{
    public const TENANT_FIELDS = ['salutation', 'first_name', 'last_name', 'company_name', 'street', 'postal_code', 'city',
        'email', 'mobile_phone', 'iban', 'bic', 'notes'];

    public const ISSUER_FIELDS = ['name', 'salutation', 'first_name', 'company_name', 'street', 'postal_code', 'city',
        'email', 'phone', 'mobile_phone', 'iban', 'bic', 'comment'];

    public const TEMPLATE_TEXT_FIELDS = ['content', 'css_content', 'header', 'footer'];

    public function write(): void
    {
        foreach ($this->context->groups as $group) {
            $this->tenants($group);
            $this->issuers($group);
            $this->categories($group);
            $this->templates($group);
        }
    }

    private function tenants(Group $group): void
    {
        $tenants = Tenant::where('user_group_id', $group->id)->orderBy('id')->get();

        if ($tenants->isNotEmpty()) {
            $this->script()->section(__('Mieter: :group', ['group' => $group->name]));
        }

        foreach ($tenants as $tenant) {
            $documents = TenantDocument::where('tenant_id', $tenant->id)->orderBy('id')->get()
                ->map(fn (TenantDocument $document) => $this->context->file(ExportFiles::DOCUMENTS,
                    self::text($document, 'file_path'), self::text($document, 'original_name'), __('Mieterdokument')))
                ->filter()->values()->all();

            $this->script()->call($this->context->vars->assign(VariableRegistry::TENANT, $tenant), 'tenant',
                [$this->context->vars->of($group)], [...self::texts($tenant, self::TENANT_FIELDS), 'documents' => $documents ?: null]);
        }
    }

    private function issuers(Group $group): void
    {
        $issuers = InvoiceIssuer::where('user_group_id', $group->id)->orderBy('id')->get();

        if ($issuers->isNotEmpty()) {
            $this->script()->section(__('Rechnungssteller und Kundenaccounts: :group', ['group' => $group->name]));
        }

        foreach ($issuers as $issuer) {
            $variable = $this->context->vars->assign(VariableRegistry::ISSUER, $issuer);
            $this->script()->call($variable, 'invoice_issuer', [$this->context->vars->of($group)], self::texts($issuer, self::ISSUER_FIELDS));

            foreach (InvoiceIssuerAccount::where('invoice_issuer_id', $issuer->id)->orderBy('id')->get() as $account) {
                $this->script()->call($this->context->vars->assign(VariableRegistry::ISSUER_ACCOUNT, $account), 'issuer_account',
                    [$this->context->vars->of($issuer), (string) self::text($account, 'customer_number')], [
                        'description' => self::text($account, 'description'),
                        'direct_debit' => self::flag($account, 'direct_debit'),
                        'notes' => self::text($account, 'notes'),
                    ]);
            }
        }
    }

    /**
     * Eigene Kategorien; Hauptkategorien vor ihren Unterkategorien ("Haupt::Unter").
     */
    private function categories(Group $group): void
    {
        $categories = CostCategory::where('user_group_id', $group->id)->get()
            ->sortBy(fn (CostCategory $category) => [substr_count((string) $category->name, CostCategory::SEPARATOR), (string) $category->name])
            ->values();

        if ($categories->isNotEmpty()) {
            $this->script()->section(__('Kategorien: :group', ['group' => $group->name]));
        }

        foreach ($categories as $category) {
            $this->script()->call(null, 'category', [$this->context->vars->of($group), (string) $category->name], [
                'is_relevant_for_billing' => self::flag($category, 'is_relevant_for_billing'),
                'is_tax_relevant' => self::flag($category, 'is_tax_relevant'),
                'is_loan_repayment' => self::flag($category, CostCategory::FIELD_LOAN_REPAYMENT) ?: null,
            ]);
        }
    }

    private function templates(Group $group): void
    {
        foreach (BillingTemplate::where('user_group_id', $group->id)->orderBy('id')->get() as $template) {
            $this->script()->section(__('Abrechnungsvorlage: :name', ['name' => $template->name]));
            $what = __('Vorlagenbild');
            $images = [];

            foreach (BillingTemplateImage::where('billing_template_id', $template->id)->orderBy('id')->get() as $image) {
                $images[(string) $image->name] = $this->context->file(ExportFiles::TEMPLATE_FILES,
                    self::text($image, 'file_path'), self::text($image, 'original_name'), $what);
            }

            $this->script()->call($this->context->vars->assign(VariableRegistry::TEMPLATE, $template), 'billing_template',
                [$this->context->vars->of($group), (string) $template->name], [
                    'header_image' => $this->context->file(ExportFiles::TEMPLATE_FILES, self::text($template, 'header_image_path'), null, $what),
                    'footer_image' => $this->context->file(ExportFiles::TEMPLATE_FILES, self::text($template, 'footer_image_path'), null, $what),
                    'images' => array_filter($images) ?: null,
                    ...self::texts($template, self::TEMPLATE_TEXT_FIELDS),
                ]);
        }
    }
}
