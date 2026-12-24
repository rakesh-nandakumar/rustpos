mod inspire;
mod make_central_admin;
mod prune_tenant_data_backups;

use laravel::schedule::{self, Schedule};

#[schedule::tasks]
fn schedule(schedule: &mut Schedule) {
    schedule.command("inspire").hourly();
}
