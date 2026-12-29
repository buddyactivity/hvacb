<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/** Kept so the catalogue screen's existing calls keep working: scratch cards are now set up as campaigns. */
final class ScratchEditor {
	public static function handle(): void {
		CampaignEditor::handle();
	}

	public static function render(): void {
		CampaignEditor::render();
	}
}
