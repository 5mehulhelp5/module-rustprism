//! Geometry, drawing and encoding with the behaviour of the framework's GD image adapter.

/// The rules of one size that decide its geometry.
#[derive(Clone, Copy, Debug)]
pub struct Rules {
    pub keep_aspect_ratio: bool,
    pub keep_frame: bool,
    pub constrain_only: bool,
}

/// Where the scaled picture sits inside the output frame, as the adapter computes it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Geometry {
    pub dst_x: i64,
    pub dst_y: i64,
    pub dst_width: i64,
    pub dst_height: i64,
    pub frame_width: i64,
    pub frame_height: i64,
}

/// The adapter's resize values for a source of the given size, step by step as `_adaptResizeValues`
/// and `_checkAspectRatio` compute them (same order of floating-point operations, same rounding).
/// `None` where the adapter throws: no dimension, a dimension below one, or a division by zero.
#[allow(clippy::cast_precision_loss, clippy::cast_possible_truncation)]
pub fn geometry(src_width: u32, src_height: u32, width: Option<i64>, height: Option<i64>, rules: Rules) -> Option<Geometry> {
    if width.is_some_and(|w| w <= 0) || height.is_some_and(|h| h <= 0) || src_width == 0 || src_height == 0 {
        return None;
    }
    let (src_width, src_height) = (f64::from(src_width), f64::from(src_height));
    let (mut frame_width, mut frame_height) = match (width, height) {
        (None, None) => return None,
        (Some(w), Some(h)) => (w as f64, h as f64),
        (None, Some(h)) if rules.keep_frame => (h as f64, h as f64),
        (Some(w), None) if rules.keep_frame => (w as f64, w as f64),
        (None, Some(h)) => ((h as f64 * (src_width / src_height)).round(), h as f64),
        (Some(w), None) => (w as f64, (w as f64 * (src_height / src_width)).round()),
    };

    let (mut dst_width, mut dst_height) = (frame_width, frame_height);
    if rules.keep_aspect_ratio {
        if rules.constrain_only && frame_width >= src_width && frame_height >= src_height {
            dst_width = src_width;
            dst_height = src_height;
        }
        if frame_height == 0.0 {
            return None;
        }
        if src_width / src_height >= frame_width / frame_height {
            dst_height = (dst_width / src_width * src_height).round().max(1.0);
        } else {
            dst_width = (dst_height / src_height * src_width).round().max(1.0);
        }
    }

    let mut dst_y = ((frame_height - dst_height) / 2.0).round();
    let mut dst_x = ((frame_width - dst_width) / 2.0).round();
    if !rules.keep_frame {
        frame_width = dst_width;
        frame_height = dst_height;
        dst_y = 0.0;
        dst_x = 0.0;
    }
    Some(Geometry {
        dst_x: dst_x as i64,
        dst_y: dst_y as i64,
        dst_width: dst_width.round() as i64,
        dst_height: dst_height.round() as i64,
        frame_width: frame_width.round() as i64,
        frame_height: frame_height.round() as i64,
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    type Row = (u32, u32, Option<i64>, Option<i64>, u8, Option<[i64; 6]>);

    fn rules(bits: u8) -> Rules {
        Rules { keep_aspect_ratio: bits & 1 != 0, keep_frame: bits & 2 != 0, constrain_only: bits & 4 != 0 }
    }

    fn rect(g: Option<Geometry>) -> Option<[i64; 6]> {
        g.map(|g| [g.dst_x, g.dst_y, g.dst_width, g.dst_height, g.frame_width, g.frame_height])
    }

    /// Every row was produced by the adapter itself (Test/golden/core.php geometry).
    #[test]
    fn matches_the_adapter_on_the_whole_grid() {
        let rows: Vec<Row> = match serde_json::from_str(include_str!("../tests/fixtures/geometry.json")) {
            Ok(rows) => rows,
            Err(e) => unreachable!("fixture must parse: {e}"),
        };
        assert!(rows.len() > 2000);
        let wrong: Vec<String> = rows
            .iter()
            .filter(|(sw, sh, w, h, bits, want)| rect(geometry(*sw, *sh, *w, *h, rules(*bits))) != *want)
            .map(|row| format!("{row:?}"))
            .collect();
        assert!(wrong.is_empty(), "{} of {} rows differ, first: {:?}", wrong.len(), rows.len(), wrong.first());
    }

    #[test]
    fn landscape_in_a_portrait_frame_is_centred() {
        let g = geometry(2000, 1500, Some(240), Some(300), rules(0b111));
        assert_eq!(rect(g), Some([0, 60, 240, 180, 240, 300]));
    }

    #[test]
    fn without_a_frame_the_output_is_the_scaled_picture() {
        let g = geometry(1500, 2000, Some(240), Some(300), rules(0b101));
        assert_eq!(rect(g), Some([0, 0, 225, 300, 225, 300]));
    }

    #[test]
    fn constrain_only_keeps_a_small_source_at_its_size_inside_the_frame() {
        let g = geometry(40, 30, Some(265), Some(265), rules(0b111));
        assert_eq!(rect(g), Some([113, 118, 40, 30, 265, 265]));
    }

    #[test]
    fn without_constrain_only_a_small_source_is_enlarged() {
        let g = geometry(40, 30, Some(265), Some(265), rules(0b011));
        assert_eq!(rect(g), Some([0, 33, 265, 199, 265, 265]));
    }

    #[test]
    fn one_missing_dimension_follows_the_source_ratio_without_a_frame() {
        let g = geometry(2000, 1500, Some(50), None, rules(0b001));
        assert_eq!(rect(g), Some([0, 0, 50, 38, 50, 38]));
        let g = geometry(2000, 1500, None, Some(50), rules(0b011));
        assert_eq!(rect(g), Some([0, 6, 50, 38, 50, 50]));
    }

    #[test]
    fn no_dimension_or_a_dimension_below_one_has_no_geometry() {
        assert_eq!(geometry(10, 10, None, None, rules(0b111)), None);
        assert_eq!(geometry(10, 10, Some(0), Some(5), rules(0b111)), None);
        assert_eq!(geometry(10, 10, Some(5), Some(-5), rules(0b111)), None);
    }

    #[test]
    fn a_frame_that_rounds_to_zero_height_has_no_geometry_as_the_adapter_divides_by_it() {
        assert_eq!(geometry(300, 1, Some(50), None, rules(0b001)), None);
    }
}
