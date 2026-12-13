<?php

namespace Tests\Feature;

use App\Models\PhotoEditGroup;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\User;
use App\Services\PhotoroomService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Category framing: every dress in the same place on the canvas.
 *
 * The photos in one category arrive from different shoots, cropped differently,
 * and a collection page shows them beside each other — so the thing that makes
 * the page look bought-from-one-brand is not the cutout, it is the product
 * landing on the same spot every time. What is asserted here is that a category
 * decides the framing outright: the same numbers whatever the run was set to
 * before, whatever the form posts alongside it, and whatever framing the SKU
 * was carrying from an earlier configuration.
 */
class PhotoEditorFramingTest extends TestCase
{
    use RefreshDatabase;

    /** The Photoroom fields that decide where the product sits. */
    private const LAYOUT_KEYS = [
        'outputSize', 'padding', 'paddingTop', 'paddingBottom', 'paddingLeft', 'paddingRight',
        'margin', 'marginTop', 'marginBottom', 'marginLeft', 'marginRight',
        'horizontalAlignment', 'verticalAlignment', 'scaling', 'referenceBox',
        'maxWidth', 'maxHeight', 'ignorePaddingAndSnapOnCroppedSides',
    ];

    private function makeSession(array $edits = []): PhotoEditSession
    {
        return PhotoEditSession::create([
            'user_id'       => User::factory()->create(['is_active' => true, 'perm_photo_editor' => true])->id,
            'name'          => 'Run',
            'onedrive_link' => 'https://example.com',
            'edits'         => array_merge(['remove_background' => true, 'background_mode' => 'white'], $edits),
            'status'        => 'configuring',
            'scan_status'   => 'scanned',
        ]);
    }

    private function group(PhotoEditSession $session, string $sku, ?array $edits = null): PhotoEditGroup
    {
        PhotoEditItem::create([
            'photo_edit_session_id' => $session->id,
            'kind'                  => 'cutout',
            'filename'              => strtolower($sku) . '.jpg',
            'sku_detected'          => $sku,
            'status'                => 'pending',
            'onedrive_drive_id'     => 'drive-1',
            'onedrive_item_id'      => 'item-' . $sku,
        ]);

        return PhotoEditGroup::create([
            'photo_edit_session_id' => $session->id,
            'sku'                   => $sku,
            'edits'                 => $edits,
        ]);
    }

    /** The layout half of what Photoroom is actually asked for. */
    private function layoutFields(array $edits): array
    {
        $fields = app(PhotoroomService::class)->buildFields($edits);

        return array_intersect_key($fields, array_flip(self::LAYOUT_KEYS));
    }

    public function test_a_category_decides_the_framing_whatever_the_form_posts_beside_it(): void
    {
        Queue::fake();

        $session = $this->makeSession(['padding' => 0.3, 'h_align' => 'left']);
        $group   = $this->group($session, 'DRESS-1');

        $this->actingAs($session->user)->post(route('photo-editor.start', $session), [
            // A stale slider and a stale alignment, exactly what a browser
            // posts when it fills the boxes in and then locks them.
            'edits'  => [
                'framing_preset' => 'women/dresses',
                'padding'        => '0.3',
                'h_align'        => 'left',
                'padding_top'    => '400',
            ],
            'groups' => [$group->id => ['lifestyle_count' => 0]],
        ])->assertRedirect(route('photo-editor.show', $session));

        $edits = $session->fresh()->edits;

        $this->assertSame('women/dresses', $edits['framing_preset']);
        $this->assertEquals(2000, $edits['width']);
        $this->assertEquals(2000, $edits['height']);
        $this->assertEquals(0.10, $edits['padding']);
        $this->assertSame('center', $edits['h_align']);
        $this->assertSame('center', $edits['v_align']);
        $this->assertSame('fit', $edits['scaling']);
        $this->assertSame('subjectBox', $edits['reference_box']);

        // The per-edge override is the one that quietly breaks a row of
        // dresses, so a category has to clear it rather than merge past it.
        $this->assertNull($edits['padding_top']);
    }

    /** Two SKUs, two histories, one category: the same request to Photoroom. */
    public function test_two_skus_in_one_category_are_framed_identically(): void
    {
        Queue::fake();

        $session = $this->makeSession();

        // One SKU was framed tight by hand last time round, the other loose
        // and bottom-aligned. Both are now told they are women's dresses.
        $tight = $this->group($session, 'DRESS-1', ['padding' => 0, 'padding_bottom' => '250px', 'v_align' => 'bottom']);
        $loose = $this->group($session, 'DRESS-2', ['padding' => 0.35, 'scaling' => 'fill', 'reference_box' => 'originalImage']);

        $this->actingAs($session->user)->post(route('photo-editor.start', $session), [
            'groups' => [
                $tight->id => ['differs' => '1', 'edits' => ['framing_preset' => 'women/dresses']],
                $loose->id => ['differs' => '1', 'edits' => ['framing_preset' => 'women/dresses']],
            ],
        ])->assertRedirect(route('photo-editor.show', $session));

        $this->assertSame(
            $this->layoutFields($tight->fresh()->edits),
            $this->layoutFields($loose->fresh()->edits),
            'two SKUs in the same category asked Photoroom for different framing',
        );

        // And the framing is the standard's, not either SKU's old one.
        $this->assertSame([
            'outputSize'          => '2000x2000',
            'padding'             => '0.1',
            'horizontalAlignment' => 'center',
            'verticalAlignment'   => 'center',
            'scaling'             => 'fit',
        ], $this->layoutFields($tight->fresh()->edits));
    }

    /** A run says which category it was held to, both levels of it. */
    public function test_a_run_reports_the_category_it_was_held_to(): void
    {
        $session = $this->makeSession(
            PhotoroomService::applyFramingPreset(PhotoroomService::defaultEdits(), 'women/dresses'),
        );

        $this->assertStringContainsString('Women → Dresses framing', $session->editSummary());
    }

    /** Footwear stands on a line; a dress hangs in the middle. */
    public function test_categories_frame_their_own_shape(): void
    {
        $dress = PhotoroomService::applyFramingPreset([], 'women/dresses');
        $shoes = PhotoroomService::applyFramingPreset([], 'footwear');

        $this->assertSame('center', $this->layoutFields($dress)['verticalAlignment']);
        $this->assertSame('bottom', $this->layoutFields($shoes)['verticalAlignment']);
    }

    /** Framing by hand is still allowed, and is not labelled as a standard. */
    public function test_framing_by_hand_keeps_what_was_typed(): void
    {
        Queue::fake();

        $session = $this->makeSession(['framing_preset' => 'women/dresses', 'padding' => 0.10]);
        $group   = $this->group($session, 'DRESS-1');

        $this->actingAs($session->user)->post(route('photo-editor.start', $session), [
            'edits'  => ['framing_preset' => '', 'padding' => '0.2', 'v_align' => 'top'],
            'groups' => [$group->id => ['lifestyle_count' => 0]],
        ]);

        $edits = $session->fresh()->edits;

        $this->assertNull($edits['framing_preset']);
        $this->assertEquals(0.2, $edits['padding']);
        $this->assertSame('top', $edits['v_align']);
    }

    /**
     * Every category's framing, pinned to what its sample measured.
     *
     * The readings are the whole value of this table, and nothing on the screen
     * would show if one drifted — a dress quietly moving from 6% to 10% looks
     * like a dress either way until it is sitting next to the twelve that
     * did not move. So the numbers are asserted rather than trusted, and
     * changing one means changing it here too, deliberately.
     */
    public function test_each_category_keeps_the_padding_its_sample_measured(): void
    {
        $measured = [
            /*
             * Re-baselined off Momon…OMN204DRZ00133_0.webp: 9.95% top and
             * bottom, the dress filling 80.10% of the height on a 2000 square.
             *
             * It was 0.06, from a 1200-square sample reading 7.4% and 4.3% with
             * the dress at 88.3%. That was believed to be what a full-length
             * dress comes to on a square canvas; the newer file, which matches
             * the skirt and top samples in canvas and naming, says it was one
             * supplier's crop. Dresses were the only category in the table not
             * reading 80% of the height.
             */
            'women/dresses'   => ['0.1',  'center'],
            'women/gown'      => ['0.08', 'center'],
            'women/top'       => ['0.1',  'center'],
            'women/t-shirt'   => ['0.1',  'center'],
            'women/blazer'    => ['0.1',  'center'],
            'women/jeans'     => ['0.1',  'center'],
            'women/skirts'    => ['0.1',  'center'],
            'women/swim-wear' => ['0.1',  'center'],
            'women/bras'      => ['0.17', 'center'],

            /*
             * 8.90% top and 9.75% bottom off 6207mbfrontview6.1 on a 2000
             * square, the shorts filling 81.35% of the height and 62.6% of
             * the width, within half a percent of centre. Rounded to 9%: a
             * little tighter than the 10% house rule, as gowns are, because
             * a tall garment fills more of the frame.
             *
             * One sample, and a pair of high-waist shorts. A short, wide
             * cincher has not been sampled.
             */
            'women/shapewear' => ['0.09', 'center'],
            'women/bags'      => ['0.18', 'bottom'],
            'women/belts'     => ['0.11', 'center'],

            /*
             * 11.1% and 11.7% left and right on the one sample, the pair
             * filling 77% of the width and 27% of the height — the width is
             * what holds a pair of sunglasses, as it holds a belt, and the two
             * landed on the same figure from unrelated samples.
             *
             * Centred, though the sample was not: it sat 53.3% down from the
             * top with 20.1% below. Nothing in the photograph explains the drop
             * — it is no floor line, the way footwear's is — and one supplier's
             * crop is not a house rule. If sunglasses are meant to hang low,
             * this pair of numbers is what to change.
             */
            'women/sunglasses' => ['0.11', 'center'],

            /*
             * 10.00% top and 10.00% bottom off CHH123ACC00447_0 on a 2000
             * square, the pack filling exactly 80.00% of the height and 29.9%
             * of the width. The house rule to the pixel, and the first sample
             * in this table that is not a garment: socks arrive packaged on a
             * backing card with a hanger hook, so the card is what the frame
             * measures, and it is a tall card.
             *
             * The men's entry was written from this same reading. If this one
             * is ever corrected, correct that one with it.
             */
            'women/socks'     => ['0.1',  'center'],
            'footwear'        => ['0.1', 'bottom'], // five shots of one sandal; the base line is 20%, below
        ];

        foreach ($measured as $key => [$padding, $valign]) {
            $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], $key));

            $this->assertSame($padding, $fields['padding'], "{$key} has drifted off its measurement");
            $this->assertSame($valign, $fields['verticalAlignment'], "{$key} no longer sits where it was measured");
        }

        // Every womenswear subcategory is accounted for, so a new one cannot be
        // added without a reading to go with it. Other departments are covered
        // by the canvas and baseline tests rather than pinned figure by figure,
        // because only womenswear has been sampled across the board.
        $women = array_filter(array_keys(PhotoroomService::framingPresetsFlat()),
            fn ($key) => str_starts_with($key, 'women/'));

        $this->assertSame([], array_diff($women, array_keys($measured)),
            'a womenswear category exists with no measurement behind it');
    }

    /**
     * Men's jeans, measured rather than assumed.
     *
     * Every other menswear entry carries the house rule unmeasured. This one
     * was checked against a real finished frame (ZLI202BTM01870, 2000
     * square) and came back 10.00% top, 10.00% bottom, the jeans filling
     * exactly 80.00% of the height — the same figure five womenswear
     * categories, including women/jeans, measured to independently. Pinned
     * so a future edit to the men catalogue doesn't quietly drop the one
     * menswear entry that has actual evidence behind it back to a guess.
     */
    public function test_mens_jeans_keeps_the_padding_its_sample_measured(): void
    {
        $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'men/jeans'));

        $this->assertSame('0.1', $fields['padding']);
        $this->assertSame('center', $fields['verticalAlignment']);
    }

    /**
     * Men's jacket, measured rather than assumed.
     *
     * Checked against a real finished frame (STR202TOP04893, a Stefano
     * Ricci hooded jacket, 2000 square): 10.00% top, 9.90% bottom, the
     * jacket filling 80.10% of the height — the house rule again, on a
     * second menswear category.
     */
    public function test_mens_jacket_keeps_the_padding_its_sample_measured(): void
    {
        $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'men/jacket'));

        $this->assertSame('0.1', $fields['padding']);
        $this->assertSame('center', $fields['verticalAlignment']);
    }

    /**
     * Men's t-shirt, measured rather than assumed.
     *
     * Checked against a real finished frame (CIN202TOP04225, 2048 square):
     * 10.01% top, 9.86% bottom, the t-shirt filling 80.13% of the height —
     * the house rule a third time, on a third menswear category.
     */
    public function test_mens_t_shirt_keeps_the_padding_its_sample_measured(): void
    {
        $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'men/t-shirt'));

        $this->assertSame('0.1', $fields['padding']);
        $this->assertSame('center', $fields['verticalAlignment']);
    }

    /**
     * Home & Linen, measured off its first sample rather than given the
     * house rule.
     *
     * Checked against a real finished frame (VSS103VAS00103, a footed urn
     * with side handles), 2000 square: 11.90% top, 11.75% bottom, the piece
     * filling 76.35% of the height — looser than the 10%/80% every garment
     * category measured to so far. Pinned so a future edit doesn't quietly
     * pull this back to a house rule it was actually measured away from.
     */
    public function test_home_and_linen_keeps_the_padding_its_sample_measured(): void
    {
        $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'home'));

        $this->assertSame('0.118', $fields['padding']);
        $this->assertSame('center', $fields['verticalAlignment']);
    }

    /**
     * Beauty was measured, not inherited.
     *
     * The request was to reuse perfume's framing. The samples say otherwise:
     * a YSL concealer sits at 8.6% and fills 82.8%, where perfume sits at
     * 10.3%/10.6% and fills 79.1%. Copying perfume across would have framed
     * every beauty product about 2% smaller than the catalogue does, which is
     * the same mistake the perfume preset itself made twice by carrying a
     * percentage over from a canvas it was not measured on.
     */
    public function test_beauty_keeps_its_own_measurement_rather_than_perfumes(): void
    {
        $beauty  = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'beauty/makeup'));
        $perfume = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'perfume'));

        $this->assertSame('0.086', $beauty['padding'] ?? null);
        $this->assertNotSame($perfume['padding'] ?? null, $beauty['padding'] ?? null,
            'beauty has quietly been given perfume\'s framing');
    }

    /**
     * Both shots of the sample product agree on 8.6%, one bound by its height
     * and one by its width — so the preset has to be a single padding applied
     * to whichever edge binds, not a height rule.
     */
    public function test_beauty_is_centred_on_both_axes(): void
    {
        $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'beauty/makeup'));

        $this->assertSame('center', $fields['verticalAlignment'] ?? null);
        $this->assertSame('center', $fields['horizontalAlignment'] ?? null);
        $this->assertArrayNotHasKey('paddingBottom', $fields,
            'a swatch photographed flat has no bottom edge to stand on');
    }

    /** Skin care follows makeup until somebody measures a jar. */
    public function test_skincare_follows_makeup(): void
    {
        $makeup   = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'beauty/makeup'));
        $skincare = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'beauty/skincare'));

        $this->assertSame($makeup['padding'] ?? null, $skincare['padding'] ?? null);
        $this->assertSame($makeup['outputSize'] ?? null, $skincare['outputSize'] ?? null);
    }

    /**
     * A ring is centred on purpose, not by omission.
     *
     * Perfume and bags stand on a base line because a row of them reads as a
     * row only when they share a floor. A ring has no floor: it is shot
     * upright, on its side or flat, and it is round enough that neither edge
     * is its bottom — so pinning it to one would make a flat band sit low and
     * an upright ring sit high, which is the raggedness a base line exists to
     * prevent.
     */
    public function test_rings_are_centred_and_stand_on_no_line(): void
    {
        $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'watches_jewellery/rings'));

        $this->assertSame('center', $fields['verticalAlignment'] ?? null);
        $this->assertSame('center', $fields['horizontalAlignment'] ?? null);
        $this->assertArrayNotHasKey('paddingBottom', $fields);
        $this->assertSame('2000x2000', $fields['outputSize'] ?? null);
    }

    /**
     * Pinned so it cannot drift back to the house rule it replaced. 10% would
     * fill 80% of the canvas with a ring where the catalogue fills 60% — a
     * third too large, and the reason this was measured rather than reasoned
     * about.
     *
     * 22%, not the measured 20.1%: shown four versions side by side the
     * operator judged the measurement to read large and chose 56% fill on the
     * eye. Both numbers are in the preset's note, because rings published
     * before this sit at the measured 60%.
     */
    public function test_rings_keep_the_padding_they_were_measured_at(): void
    {
        $rings     = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'watches_jewellery/rings'));
        $jewellery = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'watches_jewellery/jewellery'));

        $this->assertSame('0.22', $rings['padding'] ?? null);
        $this->assertNotSame($jewellery['padding'] ?? null, $rings['padding'] ?? null,
            'rings have quietly been given the house rule they were measured away from');
    }

    /**
     * A suitcase is sized by the height typed against its SKU, not by the
     * category.
     *
     * Measured off four reference cases: a case fills the same percentage of
     * the canvas as its height in centimetres. Every case used to be framed to
     * one figure, so a cabin case and a large one came out identical — which is
     * right for a shelf that lines up and wrong for luggage, where size is the
     * attribute being shopped for.
     */
    public function test_a_typed_case_height_sets_the_fill_and_beats_the_preset(): void
    {
        $fill = new \ReflectionMethod(\App\Jobs\EditPhotoItemJob::class, 'caseFill');
        $fill->setAccessible(true);

        $job = new \App\Jobs\EditPhotoItemJob(1);

        foreach ([43 => 0.43, 55 => 0.55, 65 => 0.65, 80 => 0.80] as $cm => $expected) {
            $this->assertEqualsWithDelta(
                $expected,
                $fill->invoke($job, ['case_height_cm' => $cm, 'body_fill' => 0.48]),
                0.0001,
                "a {$cm} cm case should fill {$expected} of the canvas",
            );
        }
    }

    /** Blank leaves the category's own figure alone. */
    public function test_no_typed_height_falls_back_to_the_preset(): void
    {
        $fill = new \ReflectionMethod(\App\Jobs\EditPhotoItemJob::class, 'caseFill');
        $fill->setAccessible(true);

        $job = new \App\Jobs\EditPhotoItemJob(1);

        $this->assertSame(0.48, $fill->invoke($job, ['body_fill' => 0.48]));
        $this->assertNull($fill->invoke($job, []));
        $this->assertSame(0.48, $fill->invoke($job, ['case_height_cm' => null, 'body_fill' => 0.48]));
    }

    /** Its own noun cuts out better than the category's. */
    public function test_a_ring_is_named_as_a_ring_for_segmentation(): void
    {
        $this->assertSame('the ring', PhotoroomService::productNoun('watches_jewellery/rings'));
    }

    /**
     * The categories anchored to an edge, and only those.
     *
     * Two kinds of product need it, for opposite reasons. Some stand on
     * something: a bag category holds a flat clutch and a tall top-handle bag,
     * a perfume category a squat bottle and a slim one, a luggage category a
     * cabin case and a large check-in — and only a shared bottom edge makes a
     * row of them read as a row. One hangs from something:
     * a necklace is photographed with the chain running off the top of the
     * frame, so it is anchored up there and the room is all underneath.
     *
     * Everything else floats in the middle, because a garment or a ring has no
     * edge that means anything.
     *
     * Asserted as a closed list because an override is a decision. One
     * appearing on a category that never asked for it would move that
     * category's products off the line every other one shares, and nothing on
     * the screen would say so.
     */
    public function test_only_the_anchored_categories_have_a_per_edge_override(): void
    {
        $anchored = [
            // three bags measured 19.8%, 19.9%, 18.6%
            'women/bags' => ['verticalAlignment' => 'bottom', 'paddingBottom' => '0.2'],
            // measured off a live 2000x2000 catalogue shot
            'perfume'    => ['verticalAlignment' => 'bottom', 'paddingBottom' => '0.106'],
            // a floor to stand on; the case is sized by its own body, not the handle
            'luggage'    => ['verticalAlignment' => 'bottom', 'paddingBottom' => '0.1'],
            // five shots of one sandal, 19.80% to 20.00%, 31% to 70% of the frame tall
            'footwear'   => ['verticalAlignment' => 'bottom', 'paddingBottom' => '0.2'],
            // Samsonite's own 1600x2400 canvas; the case stands on 4.6%
            'samsonite'  => ['verticalAlignment' => 'bottom', 'paddingBottom' => '0.04'],
            // two catalogue shots, both with the chain running off the top
            'watches_jewellery/necklaces' => [
                'verticalAlignment' => 'top',
                'paddingTop'        => '0',
                'paddingBottom'     => '0.1',
            ],
        ];

        foreach ($anchored as $key => $expected) {
            $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], $key));

            foreach ($expected as $field => $value) {
                $this->assertSame($value, $fields[$field] ?? null,
                    "{$key} lost the {$field} it was measured with");
            }
        }

        foreach (array_keys(PhotoroomService::framingPresetsFlat()) as $key) {
            if (isset($anchored[$key])) {
                continue;
            }

            $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], $key));

            $this->assertArrayNotHasKey('paddingBottom', $fields,
                "{$key} has a per-edge override nobody declared");
            $this->assertArrayNotHasKey('paddingTop', $fields,
                "{$key} has a per-edge override nobody declared");
        }
    }

    /**
     * A suitcase is sized by its case, not by whatever is standing on it.
     *
     * Two shots of one product — handle up and handle down — are wildly
     * different heights, so fitting "the product" put the case at 59% in one
     * and 32% in the other. Sizing the body instead puts every case at 48%,
     * measured across four samples, and the handle uses the room above it.
     *
     * 48% is not a preference: a raised handle runs 0.87x its case height on
     * this catalogue, so with the 10% floor that is the largest a case can be
     * while its handle still fits the frame.
     */
    public function test_a_suitcase_is_sized_by_its_case_not_its_handle(): void
    {
        $edits = PhotoroomService::applyFramingPreset([], 'luggage');

        $this->assertSame(0.48, $edits['body_fill'] ?? null, 'the case size every suitcase shares');

        $fields = $this->layoutFields($edits);

        $this->assertSame('0.1', $fields['paddingBottom'] ?? null, 'the floor every case stands on');
        $this->assertSame('bottom', $fields['verticalAlignment'] ?? null);
        $this->assertSame('2000x2000', $fields['outputSize'] ?? null);
        $this->assertSame('the suitcase', PhotoroomService::productNoun('luggage'));
    }

    /**
     * A necklace hangs; it does not sit.
     *
     * The measurement is unambiguous — 0% above the chain in both catalogue
     * shots — and it is the only category here anchored to the top. Centring
     * one would leave a gap above it that no other necklace on the site has.
     */
    public function test_a_necklace_hangs_from_the_top_of_the_frame(): void
    {
        $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], 'watches_jewellery/necklaces'));

        $this->assertSame('top', $fields['verticalAlignment'] ?? null);
        $this->assertSame('0', $fields['paddingTop'] ?? null, 'a necklace should touch the top edge');
        $this->assertSame('0.1', $fields['paddingBottom'] ?? null);
        $this->assertSame('the necklace', PhotoroomService::productNoun('watches_jewellery/necklaces'));
    }

    /**
     * One canvas for the whole website, whatever the category.
     *
     * Padding is what differs between categories; the canvas is what stops
     * them differing. Two masters at different sizes render the same in a grid
     * tile, so a stray canvas would not show there — it would show later, in
     * whatever reads the file itself.
     */
    public function test_every_category_shares_one_canvas_and_fits_the_product(): void
    {
        foreach (PhotoroomService::framingPresetsFlat() as $key => $preset) {
            /*
             * A preset that frames for somebody else's website is not on this
             * canvas and should not be.
             *
             * Samsonite publishes at 1600x2400 and sizes its own cases, so its
             * preset places the product on a line and resizes nothing. "One
             * canvas" is a rule about the Blue Salon catalogue, which is what
             * every other entry here is for, and the exception is named rather
             * than the rule quietly weakened.
             */
            if (!empty($preset['edits']['baseline_only'])) {
                $this->assertArrayNotHasKey('width', $preset['edits'],
                    "{$key} places rather than fits, so it must not send a canvas to Photoroom");

                continue;
            }

            $fields = $this->layoutFields(PhotoroomService::applyFramingPreset([], $key));

            $this->assertSame('2000x2000', $fields['outputSize'], "{$key} is not on the standard canvas");
            $this->assertSame('fit', $fields['scaling'], "{$key} does not fit the product to the canvas");
            $this->assertSame('center', $fields['horizontalAlignment'], "{$key} is not centred horizontally");
        }
    }

    /**
     * A key we do not know is not a standard, so it is not stored as one.
     *
     * "women_dresses" is deliberate: it is the flat key this table used before
     * it grew a main-category level, and a run holding one has to fall back to
     * its own framing rather than resolve to something near it.
     */
    public function test_an_unknown_category_is_dropped_rather_than_trusted(): void
    {
        foreach (['mens_hats', 'women_dresses', 'women/', 'women'] as $key) {
            $edits = PhotoroomService::applyFramingPreset(['padding' => 0.2], $key);

            $this->assertNull($edits['framing_preset'], "{$key} resolved to a standard it should not have");
            $this->assertEquals(0.2, $edits['padding']);
        }

        $edits = PhotoroomService::applyFramingPreset(['padding' => 0.2], 'mens_hats');

        $this->assertNull($edits['framing_preset']);
        $this->assertEquals(0.2, $edits['padding']);
    }

    /**
     * An on-model shot lands on the same canvas as the photographs.
     *
     * Generation sizes itself from its own preset, below the catalogue's 2000
     * square, and outputSize cannot correct it — applyLayout deliberately
     * withholds outputSize from a generated canvas because forcing one shape
     * into another is what produces a stretched result. Photoroom's upscaler is
     * the route, and it has to be asked for explicitly, so this pins that it is.
     *
     * It also pins the mode. This test previously asserted "ai.auto", a value
     * v2 does not accept — so the request it describes was rejected every time
     * and the job quietly fell back to the generated size. A test can hold a
     * mistake still as easily as it holds a decision.
     */
    public function test_an_on_model_shot_is_brought_up_to_the_catalogue_canvas(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $edits = $method->invoke(
            new \App\Jobs\GenerateLifestyleImageJob(1, 0),
            ['apparel_size' => 'SQUARE_HD'],
        );

        $fields = app(PhotoroomService::class)->buildFields($edits);

        $this->assertSame(PhotoroomService::UPSCALE_FAST, $fields['upscale.mode'] ?? null,
            'an on-model shot is left at whatever size generation chose');

        // "widthxheight", not a bare number — Photoroom rejects "2000".
        $this->assertSame('2000x2000', $fields['upscale.targetResolution'] ?? null);

        // Still withheld: it is the upscaler's job, not the canvas's.
        $this->assertArrayNotHasKey('outputSize', $fields);

        // And fetched losslessly, like every other image.
        $this->assertSame('png', $fields['export.format']);
    }

    /**
     * A men's category is not left to Photoroom's own, unstated choice of
     * model.
     *
     * vm_model used to pass straight through as an empty string when nobody
     * had picked one, which asks Photoroom for nothing in particular — it
     * chooses a model itself, with no idea the category was menswear.
     * Reported directly: a men's t-shirt came back on a female model,
     * walking a street in womenswear jeans. A men's category now draws from
     * MALE_VIRTUAL_MODEL_PRESETS instead of being left blank.
     */
    public function test_a_mens_category_defaults_to_a_male_model(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $edits = $method->invoke(
            new \App\Jobs\GenerateLifestyleImageJob(1, 0),
            ['framing_preset' => 'men/t-shirt'],
        );

        $this->assertContains($edits['vm_model'], PhotoroomService::MALE_VIRTUAL_MODEL_PRESETS,
            "'{$edits['vm_model']}' is not one of the male presets");
    }

    /** And a women's category draws from the corresponding pool, the same way. */
    public function test_a_womens_category_defaults_to_a_female_model(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $edits = $method->invoke(
            new \App\Jobs\GenerateLifestyleImageJob(1, 0),
            ['framing_preset' => 'women/top'],
        );

        $this->assertContains($edits['vm_model'], PhotoroomService::FEMALE_VIRTUAL_MODEL_PRESETS,
            "'{$edits['vm_model']}' is not one of the female presets");
    }

    /*
     * A configured model photo replaces the preset lottery.
     *
     * Photoroom's presets are seventeen first names with no documented
     * appearance, so a catalogue built on them gets a different stranger on
     * every image. One photograph per category gives the whole category one
     * face, through virtualModel.model.custom.imageUrl — Photoroom's own
     * Virtual Try-On, which overrides the preset.
     */
    public function test_a_configured_model_photo_is_used_for_its_category(): void
    {
        config([
            'services.photoroom.model_image_women' => 'https://cdn.example.com/her.jpg',
            'services.photoroom.model_image_men'   => 'https://cdn.example.com/him.jpg',
        ]);

        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $women = $method->invoke(new \App\Jobs\GenerateLifestyleImageJob(1, 0), ['framing_preset' => 'women/top']);
        $men   = $method->invoke(new \App\Jobs\GenerateLifestyleImageJob(1, 0), ['framing_preset' => 'men/shirts']);

        $this->assertSame('https://cdn.example.com/her.jpg', $women['vm_model_url']);
        $this->assertSame('https://cdn.example.com/him.jpg', $men['vm_model_url']);
    }

    /*
     * More than one face in a category spreads across its products.
     *
     * One model per SKU, not one per shot: three shots of one nightdress on
     * two different women read as two products. Keyed on a hash of the SKU
     * rather than a counter, because these jobs run in parallel on several
     * workers and none of them can see the others — and because a re-run of a
     * single photo then lands on the same face it had before.
     */
    public function test_two_configured_faces_are_spread_one_per_sku(): void
    {
        config(['services.photoroom.model_image_women' => 'https://cdn.example.com/a.jpg, https://cdn.example.com/b.jpg']);

        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $faceFor = fn (string $sku, int $shot) => $method->invoke(
            new \App\Jobs\GenerateLifestyleImageJob(1, $shot),
            ['framing_preset' => 'women/top'],
            $sku,
        )['vm_model_url'];

        // Every shot of one SKU is the same woman.
        $this->assertSame($faceFor('LLE-1', 0), $faceFor('LLE-1', 1));
        $this->assertSame($faceFor('LLE-1', 0), $faceFor('LLE-1', 2));

        // And both faces are in use across a catalogue.
        $used = collect(range(1, 40))->map(fn ($i) => $faceFor("SKU-{$i}", 0))->unique();

        $this->assertCount(2, $used, 'one of the configured faces is never used');
    }

    /** A URL typed for one run beats the configured default. */
    public function test_a_typed_model_photo_beats_the_configured_one(): void
    {
        config(['services.photoroom.model_image_women' => 'https://cdn.example.com/her.jpg']);

        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $edits = $method->invoke(
            new \App\Jobs\GenerateLifestyleImageJob(1, 0),
            ['framing_preset' => 'women/top', 'vm_model_url' => 'https://cdn.example.com/other.jpg'],
        );

        $this->assertSame('https://cdn.example.com/other.jpg', $edits['vm_model_url']);
    }

    /** Nothing configured leaves the preset path exactly as it was. */
    public function test_no_configured_photo_leaves_the_presets_alone(): void
    {
        config([
            'services.photoroom.model_image_women' => null,
            'services.photoroom.model_image_men'   => null,
        ]);

        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $edits = $method->invoke(new \App\Jobs\GenerateLifestyleImageJob(1, 0), ['framing_preset' => 'women/top']);

        $this->assertNull($edits['vm_model_url']);
        $this->assertContains($edits['vm_model'], PhotoroomService::FEMALE_VIRTUAL_MODEL_PRESETS);
    }

    /*
     * One backdrop across a SKU's shots, not a tour.
     *
     * The scene used to vary per shot so three lifestyle images were not three
     * of the same picture. That is lifestyle photography's rule, not a
     * catalogue's: a product page wants the garment changing against one
     * backdrop, not a model touring a street, a beach and a library in the
     * same nightdress. The pose still varies.
     */
    public function test_on_model_shots_share_one_plain_backdrop(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        foreach ([0, 1, 2] as $shot) {
            $edits = $method->invoke(
                new \App\Jobs\GenerateLifestyleImageJob(1, $shot),
                ['framing_preset' => 'women/top'],
            );

            $this->assertSame('studio', $edits['vm_scene'], "shot {$shot} wandered off the backdrop");
        }
    }

    /**
     * An operator's own choice of model is never overridden, whatever the
     * category says — only the empty default is ever replaced.
     */
    public function test_an_explicitly_chosen_model_is_never_overridden(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $edits = $method->invoke(
            new \App\Jobs\GenerateLifestyleImageJob(1, 0),
            ['framing_preset' => 'men/t-shirt', 'vm_model' => 'fiona'],
        );

        $this->assertSame('fiona', $edits['vm_model']);
    }

    /**
     * A category that is neither men's nor women's — kids, accessories,
     * unclassified — is left exactly as before: blank, for Photoroom to
     * choose. There is no gendered pool to draw from without guessing one.
     */
    public function test_an_unclassified_category_leaves_the_model_blank(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $edits = $method->invoke(
            new \App\Jobs\GenerateLifestyleImageJob(1, 0),
            ['framing_preset' => 'kids/tops'],
        );

        $this->assertSame('', $edits['vm_model']);
    }

    /**
     * Three lifestyle shots for one men's SKU do not all show the same
     * person, the same way scene and pose already vary across a group.
     */
    public function test_the_default_male_model_varies_across_a_groups_shots(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'onModelEdits');
        $method->setAccessible(true);

        $first  = $method->invoke(new \App\Jobs\GenerateLifestyleImageJob(1, 0), ['framing_preset' => 'men/t-shirt']);
        $second = $method->invoke(new \App\Jobs\GenerateLifestyleImageJob(1, 1), ['framing_preset' => 'men/t-shirt']);

        $this->assertNotSame($first['vm_model'], $second['vm_model']);
    }

    /**
     * A refused upscale costs the size, not the image.
     *
     * Photoroom does not document whether its upscaler can be combined with
     * generation, and it has answered no. So the job asks, and on a rejection
     * that names upscale it asks again without it — an on-model shot at the
     * size generation chose is worth having. Anything else must still fail
     * loudly: a quota problem is not fixed by a second identical request, and
     * finding that out would cost another credit.
     */
    public function test_a_refused_upscale_still_returns_an_on_model_shot(): void
    {
        $method = new \ReflectionMethod(\App\Jobs\GenerateLifestyleImageJob::class, 'generate');
        $method->setAccessible(true);

        $job = new \App\Jobs\GenerateLifestyleImageJob(1, 0);

        // Refuses anything carrying an upscale, accepts what is left.
        $fussy = new class extends PhotoroomService {
            public array $attempts = [];

            public function edit(string $imageContent, array $edits, string $filename = 'image.jpg'): string
            {
                $this->attempts[] = array_key_exists('upscale', $edits);

                // The first ask is refused; the separate one afterwards is not.
                if (!empty($edits['upscale']) && count($this->attempts) === 1) {
                    throw new \RuntimeException('Photoroom returned 400: The image you are trying to upscale is too big.');
                }

                return 'generated-bytes';
            }
        };

        $images = app(\App\Services\ImageProcessingService::class);

        /*
         * Three calls now, not two. The refusal names a size — Photoroom's own
         * generation comes back seven per cent over its own upscaler's
         * one-megapixel input limit — so the picture has to return before it
         * can be shrunk, and the upscale happens on its own afterwards.
         *
         * 'generated-bytes' is not a readable image, so the shrink leaves it
         * alone and the third call carries it through unchanged. What this
         * pins is the shape of the attempts: asked with, retried without,
         * then upscaled separately.
         */
        $this->assertSame('generated-bytes', $method->invoke($job, $fussy, $images, 'in', [], 'a.jpg'));
        $this->assertSame([true, false, true], $fussy->attempts,
            'the upscale was not asked for first, given up on second, and retried alone third');

        // A failure that has nothing to do with upscale is not swallowed.
        $broken = new class extends PhotoroomService {
            public function edit(string $imageContent, array $edits, string $filename = 'image.jpg'): string
            {
                throw new \RuntimeException('Photoroom quota is exhausted — available again in 4 hours.');
            }
        };

        $this->expectException(\RuntimeException::class);
        $method->invoke($job, $broken, $images, 'in', [], 'a.jpg');
    }

    /**
     * Every category can say what its product is called.
     *
     * A garment on a hanger has two routes through Photoroom: name the product
     * and the stand is cut out of the real photograph in one request, or leave
     * it blank and a generative pass erases the stand and redraws the garment —
     * an extra credit, and it has come back reshaped. The category already
     * knows the answer, so a missing noun here is a photo that quietly takes
     * the expensive, destructive route.
     */
    public function test_every_category_can_name_its_product(): void
    {
        $categories = array_keys(PhotoroomService::framingPresetsFlat());

        $this->assertSame([], array_diff($categories, array_keys(PhotoroomService::PRODUCT_NOUNS)),
            'a category exists that cannot say what its product is called');

        $this->assertSame('the t-shirt', PhotoroomService::productNoun('women/t-shirt'));
        $this->assertNull(PhotoroomService::productNoun('mens_hats'));
        $this->assertNull(PhotoroomService::productNoun(null));
    }

    /**
     * Naming the product is what keeps the cutout out of the generative pass.
     *
     * The segmentation fields have to reach Photoroom on their own, without
     * the AI-cleanup treatment being switched on — that treatment is the thing
     * that redraws, and the whole point of naming the product is to avoid it.
     */
    public function test_naming_the_product_segments_without_the_generative_pass(): void
    {
        $fields = app(PhotoroomService::class)->buildFields([
            'remove_background'            => true,
            'background_mode'              => 'white',
            'ghost_mannequin'              => false,
            'segmentation_prompt'          => 'the t-shirt',
            'segmentation_negative_prompt' => 'the hanger',
        ]);

        $this->assertSame('the t-shirt', $fields['segmentation.prompt'] ?? null,
            'the product name never reached Photoroom');
        $this->assertSame('the hanger', $fields['segmentation.negativePrompt'] ?? null);

        // Nothing here asks for a garment to be redrawn.
        $this->assertArrayNotHasKey('apparel.mode', $fields);

        /*
         * And saliency is stood down. Left to itself the model protects what it
         * judges to be the main subject, which on a garment hanging up takes in
         * the hanger — the negative prompt then loses and the stand survives,
         * which is the one thing naming the product was meant to prevent.
         */
        $this->assertSame('ignoreSalientObject', $fields['segmentation.mode'] ?? null,
            'saliency was left to overrule the description');
    }

    /** An explicitly chosen mode is still the operator's to choose. */
    public function test_a_chosen_segmentation_mode_is_not_overridden(): void
    {
        $fields = app(PhotoroomService::class)->buildFields([
            'remove_background'   => true,
            'segmentation_prompt' => 'the t-shirt',
            'segmentation_mode'   => 'keepSalientObject',
        ]);

        $this->assertSame('keepSalientObject', $fields['segmentation.mode']);
    }

    /** No description means nothing to segment by, so no mode either. */
    public function test_no_product_name_means_no_segmentation_at_all(): void
    {
        $fields = app(PhotoroomService::class)->buildFields([
            'remove_background' => true,
            'background_mode'   => 'white',
        ]);

        $this->assertArrayNotHasKey('segmentation.mode', $fields);
        $this->assertArrayNotHasKey('segmentation.prompt', $fields);
    }

    /**
     * The HD cutout header and a named product cannot travel together.
     *
     * Photoroom refuses the pair with a 400 — it decides the subject either
     * from the prompt or from its own HD matting, and asked for both it does
     * neither. The prompt has to win: it is what keeps a hanger out of shot
     * without redrawing the garment, where the header only sharpens an edge.
     */
    public function test_the_hd_header_gives_way_to_a_named_product(): void
    {
        $service = app(PhotoroomService::class);
        $cutout  = ['remove_background' => true, 'background_mode' => 'white'];

        $this->assertArrayHasKey('pr-hd-background-removal', $service->buildHeaders($cutout),
            'a plain cutout lost its HD edge for no reason');

        $this->assertArrayNotHasKey(
            'pr-hd-background-removal',
            $service->buildHeaders($cutout + ['segmentation_prompt' => 'the t-shirt']),
            'the HD header rides along with a named product, which Photoroom refuses',
        );

        // A blank name is not a name, so it must not cost the HD edge.
        $this->assertArrayHasKey(
            'pr-hd-background-removal',
            $service->buildHeaders($cutout + ['segmentation_prompt' => '   ']),
        );
    }

    /** The picker has to be on the screen the framing is chosen on. */
    public function test_the_categories_are_offered_on_the_configure_screen(): void
    {
        $session = $this->makeSession();
        $this->group($session, 'DRESS-1');

        $this->actingAs($session->user)
            ->get(route('photo-editor.configure', $session))
            ->assertOk()
            ->assertSee('Women')
            ->assertSee('Dresses')
            ->assertSee('Kids &amp; Baby', false)
            ->assertSee('Frame by hand');
    }
}
