<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Frontend\DetailTemplate;
use Ops404DataTables\Table\ChildAggregate;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The detail-template editor's second row of controls (rich detail
 * templates, the remainders slice): the extra-placeholder inserts, the
 * per-row variants and the no-code builder. DisplayTab::detail_body_section()
 * places them; docs/detail-templates.md is the contract and
 *
 * NOTHING HERE RENDERS A TEMPLATE. The insert buttons and the builder only
 * WRITE template text into a textarea (assets/js/detail-template.js); the
 * one renderer stays server-side, and the live preview below the editor is
 * how the admin sees the result -- including which variant applied. Only
 * the variant fields carry a `name` (they are settings and save with the
 * form); every builder and insert control is unnamed, so none of them can
 * ever reach the save handler.
 *
 * WHAT THE CONTROLS OFFER IS WHAT THE SAVE ACCEPTS. The aggregate menu lists
 * exactly the linked child table's VISIBLE number/currency columns -- the
 * set DetailTemplate::problems() accepts -- so a no-code author can never
 * build a template the save then refuses.
 *
 * @since 3.28.0
 */
final class DetailTemplateControls {

	/**
	 * The extra-placeholder inserts: a column menu with "its label" and the
	 * two section forms (which WRAP the current selection), and -- with a
	 * live child link -- the linked-rows count, the `{?children}` section
	 * and the aggregate menu.
	 *
	 * @param TableDef                                                            $table The table being edited.
	 * @param array{child:TableDef,parent_column:string,child_column:string}|null $link  Its live child link, or null.
	 */
	public function tokens( TableDef $table, ?array $link ): void {
		echo '<p class="o4dt-tpl-tokens" role="group" aria-label="' . esc_attr__( 'Insert a label or a show-when section', '404ops-data-tables' ) . '">';
		echo '<label>' . esc_html__( 'Column', '404ops-data-tables' ) . ' <select data-testid="csv-tables-detail-token-column">';
		foreach ( $table->columns() as $column ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $column->key() ), esc_html( $column->label() . ' (' . $column->key() . ')' ) );
		}
		echo '</select></label> ';
		foreach ( array(
			'label'  => __( 'Its label → {c1:label}', '404ops-data-tables' ),
			'if'     => __( 'Only when it has a value → {?c1}…{/?c1}', '404ops-data-tables' ),
			'unless' => __( 'Only when it is empty → {!c1}…{/!c1}', '404ops-data-tables' ),
		) as $kind => $label ) {
			printf(
				'<button type="button" class="button button-small" data-testid="csv-tables-detail-token" data-from="column" data-kind="%1$s">%2$s</button> ',
				esc_attr( $kind ),
				esc_html( $label )
			);
		}
		echo '</p>';

		if ( null === $link ) {
			return;
		}

		echo '<p class="o4dt-tpl-tokens" role="group" aria-label="' . esc_attr__( 'Insert a linked-rows placeholder', '404ops-data-tables' ) . '">';
		printf(
			'<button type="button" class="button button-small" data-testid="csv-tables-detail-token" data-token="{children.count}">%s</button> ',
			esc_html__( 'Number of linked rows → {children.count}', '404ops-data-tables' )
		);
		printf(
			'<button type="button" class="button button-small" data-testid="csv-tables-detail-token" data-open="{?children}" data-close="{/?children}">%s</button> ',
			esc_html__( 'Only when there are linked rows → {?children}…{/?children}', '404ops-data-tables' )
		);
		$options = $this->aggregate_options( $link['child'] );
		if ( array() !== $options ) {
			echo '<label>' . esc_html__( 'Linked-rows summary', '404ops-data-tables' ) . ' <select data-testid="csv-tables-detail-token-aggregate">';
			foreach ( $options as $token => $option ) {
				printf( '<option value="%1$s">%2$s</option>', esc_attr( $token ), esc_html( $option['label'] . ' → ' . $token ) );
			}
			echo '</select></label> ';
			printf(
				'<button type="button" class="button button-small" data-testid="csv-tables-detail-token" data-from="aggregate">%s</button>',
				esc_html__( 'Insert summary', '404ops-data-tables' )
			);
		}
		echo '</p>';
	}

	/**
	 * The variant slots: MAX_VARIANTS fixed fieldsets ("when column is value,
	 * use this body"), empty ones ignored at save. Fixed slots rather than
	 * add/remove buttons: the form works with scripts off, and the save
	 * handler's bound is visible in the markup.
	 *
	 * @param TableDef $table The table being edited.
	 */
	public function variants( TableDef $table ): void {
		$stored = DetailTemplate::variants( $table );

		printf(
			'<details class="o4dt-tpl-variants" data-testid="csv-tables-detail-variants"%s>',
			array() === $stored ? '' : ' open'
		);
		echo '<summary>' . esc_html__( 'Variants: a different body for some rows', '404ops-data-tables' ) . '</summary>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: how many variants a table may have. */
				__( 'Up to %d variants. A row uses the FIRST variant whose column holds exactly its value (or whose language is the visitor’s site language); every other row uses the body above. Variants follow values, not row positions, so they keep working after a refresh re-imports the rows. A variant needs the body above to be set, and its body follows the same rules.', '404ops-data-tables' ),
				DetailTemplate::MAX_VARIANTS
			)
		) . '</p>';

		for ( $index = 0; $index < DetailTemplate::MAX_VARIANTS; $index++ ) {
			$variant = $stored[ $index ] ?? array(
				'column' => '',
				'value'  => '',
				'body'   => '',
			);
			$prefix  = 'settings[child_detail][variants][' . $index . ']';
			$id      = 'o4dt-tpl-variant-' . $index;

			echo '<fieldset class="o4dt-tpl-variant" data-testid="csv-tables-detail-variant">';
			/* translators: %d: the variant's number (1-4). */
			echo '<legend>' . esc_html( sprintf( __( 'Variant %d', '404ops-data-tables' ), $index + 1 ) ) . '</legend>';

			echo '<p><label>' . esc_html__( 'When', '404ops-data-tables' ) . ' <select name="' . esc_attr( $prefix . '[column]' ) . '" data-testid="csv-tables-detail-variant-column">';
			echo '<option value="">' . esc_html__( '— not used —', '404ops-data-tables' ) . '</option>';
			foreach ( $table->columns() as $column ) {
				$label = $column->label();
				if ( ! $column->is_visible() ) {
					$label .= ' ' . __( '(hidden in table)', '404ops-data-tables' );
				}
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $column->key() ), selected( $column->key(), $variant['column'], false ), esc_html( $label ) );
			}
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( DetailTemplate::LOCALE ), selected( DetailTemplate::LOCALE, $variant['column'], false ), esc_html__( 'Site language (e.g. fr_FR)', '404ops-data-tables' ) );
			echo '</select></label> ';
			printf(
				'<label>%1$s <input type="text" class="regular-text" name="%2$s" value="%3$s" maxlength="%4$d" data-testid="csv-tables-detail-variant-value" /></label></p>',
				esc_html__( 'is exactly', '404ops-data-tables' ),
				esc_attr( $prefix . '[value]' ),
				esc_attr( $variant['value'] ),
				absint( DetailTemplate::MAX_VARIANT_VALUE )
			);

			printf( '<p><label for="%1$s">%2$s</label></p>', esc_attr( $id ), esc_html__( 'use this body instead', '404ops-data-tables' ) );
			printf(
				'<textarea id="%1$s" name="%2$s" rows="5" maxlength="%3$d" class="large-text code o4dt-tpl-variant-body" data-testid="csv-tables-detail-variant-body">%4$s</textarea>',
				esc_attr( $id ),
				esc_attr( $prefix . '[body]' ),
				absint( DetailTemplate::MAX_BODY ),
				esc_textarea( $variant['body'] )
			);
			echo '</fieldset>';
		}
		echo '</details>';
	}

	/**
	 * The no-code builder: pick fields, a layout and the linked-rows pieces,
	 * then "Write the template" composes the same template TEXT an author
	 * would type into the chosen body field (assets/js/detail-template.js).
	 * Every choice maps onto the closed vocabulary -- layout and style
	 * classes from DetailTemplate::CLASSES, `{key:label}`, `{key}` /
	 * `{key|text}`, `{?key}` sections, `{children}` and the aggregates this
	 * table's live link allows -- so its output always passes the save.
	 *
	 * The field list is built client-side (the builder is a script feature
	 * by nature); with scripts off the textarea, chips and help above remain
	 * the complete authoring path.
	 *
	 * @param TableDef                                                            $table The table being edited.
	 * @param array{child:TableDef,parent_column:string,child_column:string}|null $link  Its live child link, or null.
	 */
	public function builder( TableDef $table, ?array $link ): void {
		$strings = array(
			'showLabel' => __( 'Show its label', '404ops-data-tables' ),
			'hideEmpty' => __( 'Hide when empty', '404ops-data-tables' ),
			'plain'     => __( 'Plain text (no link or image)', '404ops-data-tables' ),
			'style'     => __( 'Style', '404ops-data-tables' ),
			'normal'    => __( 'Normal', '404ops-data-tables' ),
			'lead'      => __( 'Emphasised', '404ops-data-tables' ),
			'muted'     => __( 'Quiet', '404ops-data-tables' ),
			/* translators: %s: a column label. */
			'up'        => __( 'Move %s up', '404ops-data-tables' ),
			/* translators: %s: a column label. */
			'down'      => __( 'Move %s down', '404ops-data-tables' ),
			/* translators: %s: a column label. */
			'remove'    => __( 'Remove %s', '404ops-data-tables' ),
			'upText'    => __( 'Up', '404ops-data-tables' ),
			'downText'  => __( 'Down', '404ops-data-tables' ),
			'remText'   => __( 'Remove', '404ops-data-tables' ),
			'confirm'   => __( 'That body already has text. Press “Write the template” again to replace it.', '404ops-data-tables' ),
			/* translators: %s: the name of the body field written into, e.g. "Default body". */
			'written'   => __( 'Template written into %s. The preview below shows it; you can still edit the text by hand.', '404ops-data-tables' ),
			'nothing'   => __( 'Add at least one field (or the linked rows) first.', '404ops-data-tables' ),
			/* translators: %s: a column label. */
			'added'     => __( '%s added.', '404ops-data-tables' ),
			/* translators: %s: a column label. */
			'removed'   => __( '%s removed.', '404ops-data-tables' ),
		);

		echo '<details class="o4dt-tpl-builder" data-testid="csv-tables-detail-builder" data-strings="' . esc_attr( (string) wp_json_encode( $strings ) ) . '">';
		echo '<summary>' . esc_html__( 'Build a template without code', '404ops-data-tables' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'Choose the fields to show and how to lay them out, then write the template into a body field. It writes ordinary template text, so you can keep editing it by hand; the preview below is the real render.', '404ops-data-tables' ) . '</p>';

		echo '<p><label>' . esc_html__( 'Layout', '404ops-data-tables' ) . ' <select data-testid="csv-tables-detail-builder-layout">';
		foreach ( array(
			''                => __( 'One column', '404ops-data-tables' ),
			'o4dt-tpl-cols-2' => __( 'Two columns', '404ops-data-tables' ),
			'o4dt-tpl-cols-3' => __( 'Three columns', '404ops-data-tables' ),
		) as $value => $label ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $value ), esc_html( $label ) );
		}
		echo '</select></label> ';
		echo '<label><input type="checkbox" data-testid="csv-tables-detail-builder-card" /> ' . esc_html__( 'Frame it as a card', '404ops-data-tables' ) . '</label></p>';

		echo '<p><label>' . esc_html__( 'Field', '404ops-data-tables' ) . ' <select data-testid="csv-tables-detail-builder-column">';
		foreach ( $table->columns() as $column ) {
			$label = $column->label();
			if ( ! $column->is_visible() ) {
				$label .= ' ' . __( '(hidden in table, shown in detail)', '404ops-data-tables' );
			}
			printf( '<option value="%1$s" data-label="%2$s">%3$s</option>', esc_attr( $column->key() ), esc_attr( $column->label() ), esc_html( $label ) );
		}
		echo '</select></label> ';
		printf( '<button type="button" class="button" data-testid="csv-tables-detail-builder-add">%s</button></p>', esc_html__( 'Add field', '404ops-data-tables' ) );

		echo '<ol class="o4dt-tpl-builder-fields" data-testid="csv-tables-detail-builder-fields" aria-label="' . esc_attr__( 'Fields, in the order they show', '404ops-data-tables' ) . '"></ol>';

		if ( null !== $link ) {
			echo '<p><label><input type="checkbox" data-testid="csv-tables-detail-builder-children" /> ' . esc_html__( 'Show the linked rows', '404ops-data-tables' ) . '</label> ';
			echo '<label><input type="checkbox" data-testid="csv-tables-detail-builder-children-hide" /> ' . esc_html__( 'only when there are any', '404ops-data-tables' ) . '</label></p>';

			echo '<p><label>' . esc_html__( 'Summary line', '404ops-data-tables' ) . ' <select data-testid="csv-tables-detail-builder-summary">';
			echo '<option value="">' . esc_html__( 'None', '404ops-data-tables' ) . '</option>';
			printf( '<option value="{children.count}" data-label="%1$s">%2$s</option>', esc_attr__( 'Linked rows:', '404ops-data-tables' ), esc_html__( 'Number of linked rows', '404ops-data-tables' ) );
			foreach ( $this->aggregate_options( $link['child'] ) as $token => $option ) {
				printf( '<option value="%1$s" data-label="%2$s">%3$s</option>', esc_attr( $token ), esc_attr( $option['caption'] ), esc_html( $option['label'] ) );
			}
			echo '</select></label></p>';
		}

		echo '<p><label>' . esc_html__( 'Write into', '404ops-data-tables' ) . ' <select data-testid="csv-tables-detail-builder-target">';
		printf( '<option value="o4dt-tpl-body">%s</option>', esc_html__( 'Default body', '404ops-data-tables' ) );
		for ( $index = 0; $index < DetailTemplate::MAX_VARIANTS; $index++ ) {
			/* translators: %d: the variant's number (1-4). */
			printf( '<option value="%1$s">%2$s</option>', esc_attr( 'o4dt-tpl-variant-' . $index ), esc_html( sprintf( __( 'Variant %d', '404ops-data-tables' ), $index + 1 ) ) );
		}
		echo '</select></label> ';
		printf( '<button type="button" class="button button-secondary" data-testid="csv-tables-detail-builder-write">%s</button></p>', esc_html__( 'Write the template', '404ops-data-tables' ) );
		echo '<p class="description" role="status" data-testid="csv-tables-detail-builder-status"></p>';
		echo '</details>';
	}

	/**
	 * The aggregate tokens this link allows, labelled: one per function per
	 * VISIBLE number/currency child column -- DetailTemplate::problems()'s
	 * own acceptance rule.
	 *
	 * @return array<string,array{label:string,caption:string}> Token => menu label and the literal caption the builder writes before it.
	 */
	private function aggregate_options( TableDef $child ): array {
		$names = array(
			/* translators: %s: a column label of the linked table. */
			'sum' => array( __( 'Total of %s', '404ops-data-tables' ), __( 'Total %s:', '404ops-data-tables' ) ),
			/* translators: %s: a column label of the linked table. */
			'avg' => array( __( 'Average of %s', '404ops-data-tables' ), __( 'Average %s:', '404ops-data-tables' ) ),
			/* translators: %s: a column label of the linked table. */
			'min' => array( __( 'Lowest %s', '404ops-data-tables' ), __( 'Lowest %s:', '404ops-data-tables' ) ),
			/* translators: %s: a column label of the linked table. */
			'max' => array( __( 'Highest %s', '404ops-data-tables' ), __( 'Highest %s:', '404ops-data-tables' ) ),
		);

		$out = array();
		foreach ( $child->columns()->visible() as $column ) {
			if ( ! ChildAggregate::accepts( $column ) ) {
				continue;
			}
			foreach ( $names as $func => $pair ) {
				$out[ '{children.' . $func . ':' . $column->key() . '}' ] = array(
					'label'   => sprintf( $pair[0], $column->label() ),
					'caption' => sprintf( $pair[1], $column->label() ),
				);
			}
		}

		return $out;
	}
}
