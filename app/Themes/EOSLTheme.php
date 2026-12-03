<?php

namespace App\Themes;

/**
 * Individuelles Theme für die Evangelische Oberschule Lunzenau (EOSL).
 *
 * Farben aus Logo und Webauftritt der Schule:
 *  - Navy  #002255  (Schriftzug im Logo, Footer der Webseite)
 *  - Gelb  #e9dc11  (Sonne/Kreis im Logo)
 *  - Grün  #007838  (Baum im Logo, für weiße Schrift leicht abgedunkelt)
 *  - Rosa  #f2849e  (Akzentfarbe der Webseite, für weiße Schrift als #c23a5e)
 *
 * Gelb trägt keine weiße Schrift (zu wenig Kontrast) und wird deshalb nur
 * als Fläche mit Navy-Text oder als dekorativer Akzent eingesetzt.
 */
class EOSLTheme extends AbstractTheme
{
    public function id(): string
    {
        return 'eosl';
    }

    public function name(): string
    {
        return 'Ev. Oberschule Lunzenau';
    }

    public function description(): string
    {
        return 'Das individuelle Design für die Evangelische Oberschule Lunzenau – mit dem Navyblau, dem Sonnengelb und dem Baumgrün aus dem Schullogo.';
    }

    public function previewImage(): ?string
    {
        return '/img/themes/preview-eosl.svg';
    }

    public function variables(): array
    {
        return [
            '--color-primary'           => '#002255', // Logo Navy
            '--color-primary-dark'      => '#001638', // Dunkleres Navy
            '--color-primary-light'     => '#e8edf6', // Sehr helles Navy
            '--color-secondary'         => '#007838', // Logo Baumgrün
            '--color-sidebar-bg'        => '#ffffff',
            '--color-sidebar-bg-mid'    => '#fdfcf3', // Hauch von Sonnengelb
            '--color-sidebar-border'    => '#e3e4e6',
            '--color-sidebar-text'      => '#4b5563',
            '--color-sidebar-text-muted'=> '#6b7280',
            '--color-sidebar-footer-bg' => '#fdfcf3',
            '--color-sidebar-footer-border' => '#e3e4e6',
            '--color-sidebar-logo-bg'   => '#002255', // Navy wie der Footer der Webseite
            '--color-sidebar-logo-border' => '#001638',
            '--color-sidebar-active-bg' => '#002255', // Navy
            '--color-sidebar-hover-bg'  => '#f7f1a8', // Helles Sonnengelb
            '--color-sidebar-hover-text'=> '#002255', // Navy-Text auf Gelb
            '--color-sidebar-admin-border' => '#d1d5db',
            '--color-sidebar-admin-label'  => '#002255',
            '--color-sidebar-admin-icon'   => '#002255',
            '--color-navbar-bg'         => '#ffffff',
            '--color-navbar-text'       => '#002255',
            '--color-navbar-border'     => '#e5e7eb',
            '--color-navbar-user-btn-bg'=> '#f3f4f6',
            '--color-navbar-user-btn-hover' => '#e5e7eb',
            '--color-body-bg'           => '#f4f5f8',
            '--color-surface-subtle'    => '#f9fafb',
            '--color-card-bg'           => '#ffffff',
            '--color-card-border'       => '#e5e7eb',
            '--color-text-primary'      => '#111827',
            '--color-text-secondary'    => '#636b78',
            '--color-mobile-nav-bg'     => '#ffffff',
            '--color-mobile-nav-text'   => '#6b7280',
            '--color-input-bg'          => '#ffffff',
            '--color-input-border'      => '#d1d5db',
            '--color-input-placeholder' => '#9ca3af',
            '--color-avatar-bg'         => '#002255', // Navy
            '--color-badge-bg'          => '#c23a5e', // Rosa der Webseite, abgedunkelt
            '--border-radius-base'      => '0.5rem',
            '--font-family-base'        => "'Inter', ui-sans-serif, system-ui, sans-serif",
            '--app-bg'                  => '#f4f5f8',
            '--app-text'                => '#111827',

            // === Layout & Global Headers ===
            '--color-main-header-bg'    => '#001638', // Dunkles Navy

            // === LISTE TYP A: "Termine" (Fokus-Typ mit Navy-Header) ===
            '--color-card-a-header-bg'  => '#002255',
            '--color-card-a-header-text'=> '#ffffff',
            '--color-card-a-bg'         => '#ffffff',
            '--color-card-a-btn-bg'     => '#002255',
            '--color-card-a-btn-text'   => '#ffffff',
            '--color-badge-termin-bg'   => '#fff1a1', // Logo-Sonnengelb (Pills in Listenkarten)
            '--color-badge-termin-text' => '#002255',

            // === LISTE TYP B: "Eintragungen" (aktuell nur in der Design-Vorschau genutzt) ===
            '--color-card-b-header-bg'  => '#fbf7cc', // Zartes Sonnengelb
            '--color-card-b-header-text'=> '#002255', // Navy
            '--color-card-b-bg'         => '#ffffff',
            '--color-card-b-btn-bg'     => 'transparent',
            '--color-card-b-btn-border' => '#002255',
            '--color-card-b-btn-text'   => '#002255',
            '--color-card-b-btn-hover'  => '#e8edf6',
            '--color-badge-eintrag-bg'  => '#e2e8f0',
            '--color-badge-eintrag-text'=> '#475569',

            // === Sonder-Status ===
            '--color-badge-inactive-bg' => '#ffedd5',
            '--color-badge-inactive-text'=> '#c2410c',
            '--color-text-success'      => '#007838',
            '--color-text-main'         => '#111827',
            '--color-text-muted'        => '#636b78',

            // === Widget / Karten-Kopfzeilen ===
            // Primär (Navy) – Nachrichten, aktuelle Listen
            '--color-widget-primary-from'    => '#002255',
            '--color-widget-primary-to'      => '#0a3370',
            '--color-widget-primary-border'  => '#001638',
            // Erfolg (Logo-Grün) – Termine, CheckIn, Terminlisten
            '--color-widget-success-from'    => '#007838',
            '--color-widget-success-to'      => '#006b31',
            '--color-widget-success-border'  => '#005226',
            '--color-widget-success-accent'  => '#15944c',
            // Akzent (Rosa der Webseite) – Statistiken / Rückmeldungen
            '--color-widget-accent-from'     => '#c23a5e',
            '--color-widget-accent-to'       => '#a32c4d',
            '--color-widget-accent-border'   => '#82213c',
            // Warnung (Amber/Orange) – abgedunkelt, damit weiße Schrift AA erreicht
            '--color-widget-warning-from'    => '#b45309',
            '--color-widget-warning-to'      => '#c2410c',
            '--color-widget-warning-border'  => '#9a3412',
            // Helle Widget-Hintergründe
            '--color-widget-primary-bg'      => '#e8edf6',
            '--color-widget-success-bg'      => '#e9f7ef',
            '--color-widget-accent-bg'       => '#fdecf1',
            '--color-widget-warning-bg'      => '#fffbeb',
            // Gemeinsam
            '--color-widget-header-text'     => '#ffffff',
            '--color-widget-body-bg'         => '#f9fafb',
            // Warning Alert-Banner
            '--color-warning-bg'             => '#fef3c7',
            '--color-warning-border'         => '#f59e0b',
            '--color-warning-icon-bg'        => '#f59e0b',
            '--color-warning-text'           => '#78350f',
            '--color-warning-text-secondary' => '#92400e',
            '--color-warning-btn-bg'         => '#b45309',
            '--color-warning-btn-hover'      => '#92400e',
            // Losung (Verlauf Navy → Baumgrün, Sonnengelb als Icon-Akzent)
            '--color-losung-header-from'     => '#002255',
            '--color-losung-header-to'       => '#007838',
            '--color-losung-icon-bg'         => '#fbf7cc',
            '--color-losung-icon-color'      => '#002255',
            '--color-losung-icon2-bg'        => '#e9f7ef',
            '--color-losung-icon2-color'     => '#007838',
            '--color-losung-outer-bg'        => 'linear-gradient(to bottom right, #e8edf6, #fbf7cc)',
        ];
    }
}
