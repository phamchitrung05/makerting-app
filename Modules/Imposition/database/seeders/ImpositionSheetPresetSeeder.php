<?php

namespace Modules\Imposition\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Imposition\Models\ImpositionSheetPreset;

/**
 * Khởi tạo 2 phôi khổ giấy chuẩn của xưởng Malibu Print (`33×42` mặc định & `33×48`).
 */
class ImpositionSheetPresetSeeder extends Seeder
{
    public function run(): void
    {
        $malibu33x42 = [
            'name'            => 'Khổ 33×42 cm (Malibu Print Chuẩn)',
            'width_mm'        => 330.00,
            'height_mm'       => 420.00,
            'margin_top_mm'   => 2.50,
            'margin_right_mm' => 2.50,
            'margin_bottom_mm'=> 2.50,
            'margin_left_mm'  => 2.50,
            'safe_box_json'   => [
                'x'             => 2.5,
                'y'             => 2.5,
                'width'         => 325.0,
                'height'        => 415.0,
                'keepout_rects' => [
                    ['x' => 2.5, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 318.0, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 2.5, 'y' => 408.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 318.0, 'y' => 408.0, 'width' => 9.5, 'height' => 6.0],
                ],
            ],
            'default_gap_mm'    => 2.00,
            'template_pdf_path' => 'templates/bon-330x420-malibu.pdf',
            'marks_json'        => [
                ['corner' => 'top_left', 'x_mm' => 9.0, 'y_mm' => 9.0, 'diameter_mm' => 5.0],
                ['corner' => 'top_right', 'x_mm' => 321.0, 'y_mm' => 9.0, 'diameter_mm' => 5.0],
                ['corner' => 'bottom_left', 'x_mm' => 9.0, 'y_mm' => 411.0, 'diameter_mm' => 5.0],
                ['corner' => 'bottom_right', 'x_mm' => 321.0, 'y_mm' => 411.0, 'diameter_mm' => 5.0],
            ],
            'plt_profile_json' => [
                'units_per_mm'        => 40.0,
                'header_raw'          => 'PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;',
                'footer_raw'          => 'PU;!PG;',
                'sheet_width_mm'      => 330.0,
                'sheet_height_mm'     => 420.0,
                'mark_offset_x_mm'    => 9.0,
                'mark_offset_y_mm'    => 9.0,
                'mark_diameter_mm'    => 5.0,
                'mark_span_width_mm'  => 312.0,
                'mark_span_height_mm' => 402.0,
                'origin_at_mark'      => 'top_left',
                'axis_swapped'        => true,
            ],
            'cut_layer_config_json' => [
                'layer_name'          => 'Cut Layer',
                'has_ocg_cut_layer'   => true,
                'has_ocg_mark_layer'  => true,
                'has_ocg_assist_layer'=> true,
                'stroke_width_pt'     => 0.283,
                'stroke_cmyk'         => [0, 0, 0, 1],
                'requires_spot_color' => false,
                'print_color_space'   => 'DeviceRGB',
            ],
            'is_default' => true,
            'is_active'  => true,
        ];

        ImpositionSheetPreset::query()->firstOrCreate(
            ['code' => 'malibu_330x420'],
            $malibu33x42,
        );

        ImpositionSheetPreset::query()->firstOrCreate(
            ['code' => 'malibu_330x480'],
            [
                'name'             => 'Khổ 33×48 cm (A3 Dài)',
                'width_mm'         => 330.00,
                'height_mm'        => 480.00,
                'margin_top_mm'    => 2.50,
                'margin_right_mm'  => 2.50,
                'margin_bottom_mm' => 2.50,
                'margin_left_mm'   => 2.50,
                'safe_box_json'    => [
                    'x'             => 2.5,
                    'y'             => 2.5,
                    'width'         => 325.0,
                    'height'        => 475.0,
                    'keepout_rects' => [
                        ['x' => 2.5, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                        ['x' => 318.0, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                        ['x' => 2.5, 'y' => 468.0, 'width' => 9.5, 'height' => 6.0],
                        ['x' => 318.0, 'y' => 468.0, 'width' => 9.5, 'height' => 6.0],
                    ],
                ],
                'default_gap_mm'   => 2.00,
                'marks_json'       => [
                    ['corner' => 'top_left', 'x_mm' => 9.0, 'y_mm' => 9.0, 'diameter_mm' => 5.0],
                    ['corner' => 'top_right', 'x_mm' => 321.0, 'y_mm' => 9.0, 'diameter_mm' => 5.0],
                    ['corner' => 'bottom_left', 'x_mm' => 9.0, 'y_mm' => 471.0, 'diameter_mm' => 5.0],
                    ['corner' => 'bottom_right', 'x_mm' => 321.0, 'y_mm' => 471.0, 'diameter_mm' => 5.0],
                ],
                'plt_profile_json' => [
                    'units_per_mm'        => 40.0,
                    'header_raw'          => 'PS19200,13200,360,360,4,200;MD0,0,18480,12480,4;IN;PA;SP1;SP2;',
                    'footer_raw'          => 'PU;!PG;',
                    'sheet_width_mm'      => 330.0,
                    'sheet_height_mm'     => 480.0,
                    'mark_offset_x_mm'    => 9.0,
                    'mark_offset_y_mm'    => 9.0,
                    'mark_diameter_mm'    => 5.0,
                    'mark_span_width_mm'  => 312.0,
                    'mark_span_height_mm' => 462.0,
                    'origin_at_mark'      => 'top_left',
                    'axis_swapped'        => true,
                ],
                'cut_layer_config_json' => [
                    'layer_name'          => 'Cut Layer',
                    'stroke_width_pt'     => 0.283,
                    'stroke_cmyk'         => [0, 0, 0, 1],
                    'requires_spot_color' => false,
                    'print_color_space'   => 'DeviceRGB',
                ],
                'is_default' => false,
                'is_active'  => true,
            ],
        );
    }
}
