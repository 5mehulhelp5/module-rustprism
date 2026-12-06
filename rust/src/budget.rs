//! The memory budget: every job is admitted with its weight in bytes and waits until that fits.

use std::sync::{Condvar, Mutex, MutexGuard, PoisonError};

/// Bytes the jobs running at the same time may take together.
///
/// Jobs are admitted in the order they ask, so a heavy one is not overtaken for ever by lighter
/// ones. A job heavier than the whole budget is admitted when no other is running, and runs alone.
pub struct Budget {
    total: u64,
    state: Mutex<State>,
    changed: Condvar,
}

struct State {
    /// The weights of the admitted jobs together.
    in_use: u64,
    /// The place in the queue the next job to ask is given, and the place that is admitted next.
    next_place: u64,
    serving: u64,
}

impl State {
    fn fits(&self, weight: u64, total: u64) -> bool {
        self.in_use == 0 || self.in_use.saturating_add(weight) <= total
    }
}

/// A job's share of the budget, given back when this is dropped.
pub struct Admitted<'a> {
    budget: &'a Budget,
    weight: u64,
}

impl Budget {
    pub fn new(total: u64) -> Self {
        Self {
            total,
            state: Mutex::new(State {
                in_use: 0,
                next_place: 0,
                serving: 0,
            }),
            changed: Condvar::new(),
        }
    }

    pub fn total(&self) -> u64 {
        self.total
    }

    /// The numbers stay right when a job panics while it holds the lock, so a poisoned lock is used
    /// as it is.
    fn state(&self) -> MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// Waits for this job's turn and until `weight` fits next to the jobs already admitted.
    pub fn admit(&self, weight: u64) -> Admitted<'_> {
        let mut state = self.state();
        let place = state.next_place;
        state.next_place += 1;
        while state.serving != place || !state.fits(weight, self.total) {
            state = self
                .changed
                .wait(state)
                .unwrap_or_else(PoisonError::into_inner);
        }
        state.in_use = state.in_use.saturating_add(weight);
        state.serving += 1;
        drop(state);
        // The job behind this one may fit as well.
        self.changed.notify_all();
        Admitted {
            budget: self,
            weight,
        }
    }
}

impl Admitted<'_> {
    /// Changes this job's weight to `weight` when that fits at once next to the other jobs; `false`
    /// leaves the weight as it was.
    pub fn resize(&mut self, weight: u64) -> bool {
        let mut state = self.budget.state();
        let others = state.in_use.saturating_sub(self.weight);
        if weight > self.weight && others != 0 && others.saturating_add(weight) > self.budget.total
        {
            return false;
        }
        state.in_use = others.saturating_add(weight);
        drop(state);
        if weight < self.weight {
            self.budget.changed.notify_all();
        }
        self.weight = weight;
        true
    }
}

impl Drop for Admitted<'_> {
    fn drop(&mut self) {
        let mut state = self.budget.state();
        state.in_use = state.in_use.saturating_sub(self.weight);
        drop(state);
        self.budget.changed.notify_all();
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::atomic::{AtomicU64, Ordering};

    #[test]
    fn a_weight_is_resized_only_when_it_fits_next_to_the_others() {
        let budget = Budget::new(100);
        let mut first = budget.admit(30);
        let mut second = budget.admit(30);
        assert!(first.resize(70));
        assert!(!second.resize(31));
        assert!(second.resize(10));
        assert!(first.resize(90));
        drop(second);
        // Alone, a job may weigh more than the whole budget.
        assert!(first.resize(500));
        drop(first);
        assert_eq!(budget.state().in_use, 0);
    }

    #[test]
    fn jobs_side_by_side_stay_inside_the_budget_and_a_heavier_one_runs_alone() {
        let budget = Budget::new(100);
        let (running, heaviest) = (AtomicU64::new(0), AtomicU64::new(0));
        let weights: Vec<u64> = (0..200).map(|i| [10, 60, 35, 250, 100, 1][i % 6]).collect();
        std::thread::scope(|scope| {
            for part in weights.chunks(25) {
                let (budget, running, heaviest) = (&budget, &running, &heaviest);
                scope.spawn(move || {
                    for weight in part {
                        let admitted = budget.admit(*weight);
                        let now = running.fetch_add(*weight, Ordering::SeqCst) + weight;
                        assert!(now <= 100 || now == *weight, "{now} with {weight}");
                        heaviest.fetch_max(now, Ordering::SeqCst);
                        std::thread::yield_now();
                        running.fetch_sub(*weight, Ordering::SeqCst);
                        drop(admitted);
                    }
                });
            }
        });
        assert_eq!(heaviest.load(Ordering::SeqCst), 250);
        assert_eq!(budget.state().in_use, 0);
    }
}
