//! `App\Support\Deals\DealCoverage`: which products a deal covers.

use laravel::db::{self, AssertSqlSafe, Builder, Condition, any, col};
use serde::{Deserialize, Serialize};

use crate::models::catalog::Product;
use crate::models::promotions::{Deal, DealGroup};
use crate::support::shared;
use crate::tenancy::Scoped;
use crate::tenancy::scope::never;

/// The product columns that a group names. A product has to match each of them.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct GroupColumns {
    pub supplier_id: Option<u64>,
    pub main_category_id: Option<u64>,
    pub sub_category_id: Option<u64>,
}

/// Product ids: given, or a query for them.
#[derive(Clone, Debug)]
pub enum Listed {
    Ids(Vec<u64>),
    Query(Builder),
}

/// Which products a deal covers, as a constraint on a products query: every product, or those in
/// any of its groups plus those picked one by one, less the exempt ones.
///
/// The one place that rule is written. The tills, the invoice engine and the deal form (a deal
/// not saved yet) all go through it, so the list a manager checks is the list that is discounted.
/// It is evaluated when asked, so a product added to a covered category later is in the deal too.
#[derive(Clone, Debug)]
pub struct DealCoverage {
    everything: bool,
    groups: Vec<GroupColumns>,
    picked: Listed,
    exempt: Listed,
}

impl DealCoverage {
    pub fn new(everything: bool, groups: &[GroupColumns], picked: Listed, exempt: Listed) -> Self {
        Self {
            everything,
            groups: groups
                .iter()
                .map(GroupColumns::given)
                // A group with nothing chosen yet is not "everything".
                .filter(|group| *group != GroupColumns::default())
                .collect(),
            picked,
            exempt,
        }
    }

    pub async fn of(deal: &Deal) -> laravel::Result<Self> {
        let listed = |exempt: bool| {
            Listed::Query(
                shared::table("deal_products")
                    .select(["product_id"])
                    .filter(col("deal_id").eq(deal.id))
                    .filter(col("is_exempt").eq(exempt)),
            )
        };
        let groups = match deal.groups.try_loaded() {
            Some(groups) => groups.iter().map(GroupColumns::from).collect::<Vec<_>>(),
            None => DealGroup::scoped()
                .await?
                .filter(DealGroup::deal_id.eq(deal.id))
                .get()
                .await?
                .iter()
                .map(GroupColumns::from)
                .collect(),
        };

        Ok(Self::new(deal.applies_to_all, &groups, listed(false), listed(true)))
    }

    /// Whether nothing at all has been chosen yet. Only known for a deal given as lists.
    pub fn is_empty(&self) -> bool {
        !self.everything && self.groups.is_empty() && matches!(&self.picked, Listed::Ids(ids) if ids.is_empty())
    }

    /// The products the deal was pointed at, exempt ones included.
    pub async fn matched(&self) -> laravel::Result<Builder<Product>> {
        Ok(self.constrain(Product::scoped().await?, true))
    }

    /// The products the deal discounts.
    pub async fn covered(&self) -> laravel::Result<Builder<Product>> {
        Ok(self.constrain(Product::scoped().await?, false))
    }

    pub fn constrain<M>(&self, products: Builder<M>, with_exempt: bool) -> Builder<M> {
        let products = if self.everything {
            products
        } else {
            let groups = self.groups.iter().map(GroupColumns::condition);

            products.filter(any([self.picked.condition()].into_iter().chain(groups)))
        };

        if with_exempt {
            products
        } else {
            products.filter(!self.exempt.condition())
        }
    }
}

impl From<&DealGroup> for GroupColumns {
    fn from(group: &DealGroup) -> Self {
        Self {
            supplier_id: group.supplier_id,
            main_category_id: group.main_category_id,
            sub_category_id: group.sub_category_id,
        }
    }
}

impl GroupColumns {
    /// Only the columns that name something.
    fn given(&self) -> Self {
        let given = |id: Option<u64>| id.filter(|id| *id > 0);

        Self {
            supplier_id: given(self.supplier_id),
            main_category_id: given(self.main_category_id),
            sub_category_id: given(self.sub_category_id),
        }
    }

    fn condition(&self) -> Condition {
        [
            ("products.supplier_id", self.supplier_id),
            ("products.main_category_id", self.main_category_id),
            ("products.sub_category_id", self.sub_category_id),
        ]
        .into_iter()
        .filter_map(|(column, id)| Some(col(column).eq(id?)))
        .reduce(|all, condition| all & condition)
        .unwrap_or_else(never)
    }
}

impl Listed {
    /// Whether the product is listed. The ids are written into the statement, not bound: a list
    /// can be longer than the number of placeholders a database accepts.
    pub fn condition(&self) -> Condition {
        match self {
            Self::Ids(ids) => ids_condition("products.id", ids),
            Self::Query(query) => col("products.id").is_in(query.clone()),
        }
    }
}

/// `whereIntegerInRaw($column, $ids)`.
pub fn ids_condition(column: &str, ids: &[u64]) -> Condition {
    if ids.is_empty() {
        return never();
    }
    let ids = ids.iter().map(u64::to_string).collect::<Vec<_>>().join(", ");

    db::raw!(AssertSqlSafe(format!("{column} in ({ids})"))).into()
}
