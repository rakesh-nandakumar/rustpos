//! `App\Services\Tenancy\TableTopology`: orders tables by their foreign keys, so that children are
//! deleted before their parents and inserted after them.

use std::collections::HashSet;

/// The tables, each after the ones that it depends on. `dependencies` names each table with the
/// tables it must come after; one that isn't in the list itself doesn't count.
///
/// Tables that depend on each other in a circle come last, in the order given. The caller must put
/// off the links between them.
pub fn order<'a>(dependencies: &[(&'a str, Vec<&'a str>)]) -> Vec<&'a str> {
    let names: HashSet<&str> = dependencies.iter().map(|(name, _)| *name).collect();
    let mut waiting: Vec<_> = dependencies.iter().collect();
    let mut placed = HashSet::new();
    let mut order = Vec::with_capacity(waiting.len());

    while !waiting.is_empty() {
        let before = waiting.len();
        waiting.retain(|(name, targets)| {
            let blocked = targets
                .iter()
                .any(|target| target != name && names.contains(target) && !placed.contains(target));
            if !blocked {
                placed.insert(*name);
                order.push(*name);
            }
            blocked
        });
        if waiting.len() == before {
            order.extend(waiting.iter().map(|(name, _)| *name));
            break;
        }
    }

    order
}

#[cfg(test)]
mod tests {
    use super::order;

    #[test]
    fn parents_come_first() {
        let tables = [
            ("lines", vec!["orders", "products", "missing"]),
            ("orders", vec!["orders"]),
            ("products", vec![]),
        ];

        assert_eq!(order(&tables), ["orders", "products", "lines"]);
    }

    #[test]
    fn a_circle_keeps_the_order_given() {
        let tables = [("users", vec!["roles"]), ("roles", vec!["users"]), ("logs", vec![])];

        assert_eq!(order(&tables), ["logs", "users", "roles"]);
    }
}
