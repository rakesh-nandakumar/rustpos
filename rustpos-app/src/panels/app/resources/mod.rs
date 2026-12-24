//! `App\Filament\Resources`, one file for each.

mod branch_resource;
mod department_resource;
mod main_category_resource;
mod sub_category_resource;
mod unit_of_measure_resource;

pub use branch_resource::BranchResource;
pub use department_resource::DepartmentResource;
pub use main_category_resource::MainCategoryResource;
pub use sub_category_resource::SubCategoryResource;
pub use unit_of_measure_resource::UnitOfMeasureResource;
