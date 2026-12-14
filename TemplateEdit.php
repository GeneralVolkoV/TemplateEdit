<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

class TemplateEdit extends SpecialPage {

	protected $article;
	protected $articleprefix;
	protected $articleautomatic;
	protected $templatename;
	protected $template;
	protected $save;
	protected $newpage;
	protected $deleteold;

	public function __construct() {
		// Since MW 1.47 only the name may be passed; the restriction
		// is provided by getRestriction() below.
		parent::__construct( 'TemplateEdit' );
	}

	public function getRestriction(): string {
		return 'edit';
	}

	public function doesWrites(): bool {
		return true;
	}

	protected function getGroupName(): string {
		return 'wiki';
	}

	public static function onSidebarBeforeOutput( $skin, &$sidebar ): void {
		$title = $skin->getRelevantTitle();
		if ( !$title || !$title->canExist() ) {
			return;
		}
		$sidebar['TOOLBOX']['templateedit'] = [
			'msg' => 'templateedit',
			'href' => SpecialPage::getTitleFor( 'TemplateEdit' )
				->getLocalURL( [ 'article' => $title->getPrefixedDBkey() ] ),
			'id' => 't-templateedit',
		];
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkPermissions();

		$request = $this->getRequest();
		$out = $this->getOutput();

		$this->article = trim( $request->getText( 'article', $subPage ?? '' ) );
		$this->articleprefix = $request->getText( 'articleprefix' );
		$this->articleautomatic = $request->getText( 'articleautomatic' );
		$this->templatename = $request->getText( 'templatename' );
		$this->template = $request->getText( 'template' );
		$this->save = $request->getText( 'save' ) === '1';
		$this->newpage = $request->getText( 'newpage' );

		$title = $this->article !== '' ? Title::newFromText( $this->article ) : null;
		if ( !$title || !$title->canExist() ) {
			$this->showStartingForm();
			return;
		}

		$out->setHTMLTitle( $title->getPrefixedText() . ' - ' . $out->getHTMLTitle() );

		$services = MediaWikiServices::getInstance();
		if ( !$services->getPermissionManager()->userCan( 'edit', $this->getUser(), $title ) ) {
			throw new PermissionsError( 'edit' );
		}

		$wikiPage = $services->getWikiPageFactory()->newFromTitle( $title );

		if ( $title->exists() ) {
			// Existing article
			$source = $this->getPageText( $wikiPage );
		} else {
			// Creating a page must come from our own form (POST + token),
			// not from a plain link.
			if ( !$this->isValidPost() ) {
				$this->showStartingForm();
				return;
			}
			if ( $this->templatename !== '' ) {
				// New article with template
				$source = '{{' . $this->templatename . '}}';
				if ( $this->articleautomatic === '1' ) {
					$source .= "\n\n"
						. $this->msg( 'templateedit-missingdescription' )->inContentLanguage()->text()
						. "\n\n{{" . $this->templatename . ' Automatik}}';
				}
				$summary = $this->msg( 'templateedit-templatecreated', $this->templatename )->text();
			} else {
				// New article without template
				$source = '';
				$summary = $this->msg( 'templateedit-notemplatecreated' )->text();
			}
			if ( !$this->savePage( $wikiPage, $source, $summary ) ) {
				return;
			}
		}

		if ( $this->newpage === '1' ) {
			$this->showCreatedMessage( $title );
			return;
		}

		if ( $source === '' ) {
			throw new ErrorPageError( 'templateedit', 'templateedit-error-nosource' );
		}

		// No template selected
		if ( $this->template === '' ) {
			$this->showSelectTemplateForm( $title, $source );
			return;
		}

		$templates = TemplateEditParser::getTemplates( $source );
		if ( !ctype_digit( $this->template ) || (int)$this->template >= count( $templates ) ) {
			throw new ErrorPageError( 'templateedit', 'templateedit-error-notemplate' );
		}
		$index = (int)$this->template;

		if ( !$this->save ) {
			$this->showEditForm( $title, $source, $index );
		} else {
			if ( !$this->isValidPost() ) {
				throw new ErrorPageError( 'sessionfailure-title', 'sessionfailure' );
			}
			$this->showSavedMessage( $title, $source, $index, $wikiPage );
		}
	}

	/* ---------- Helpers ---------- */

	private function getPageText( $wikiPage ): string {
		$content = $wikiPage->getContent( RevisionRecord::RAW );
		return $content instanceof TextContent ? $content->getText() : '';
	}

	private function savePage( $wikiPage, string $text, string $summary ): bool {
		$updater = $wikiPage->newPageUpdater( $this->getUser() );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
		$updater->saveRevision( CommentStoreComment::newUnsavedComment( $summary ) );
		$status = $updater->getStatus();
		if ( !$status->isOK() ) {
			foreach ( $status->getMessages() as $message ) {
				$this->getOutput()->addHTML( Html::errorBox( $this->msg( $message )->parse() ) );
			}
			return false;
		}
		return true;
	}

	private function tokenField(): string {
		return Html::hidden( 'wpEditToken',
			$this->getContext()->getCsrfTokenSet()->getToken()->toString() );
	}

	private function isValidPost(): bool {
		return $this->getRequest()->wasPosted()
			&& $this->getContext()->getCsrfTokenSet()->matchTokenField( 'wpEditToken' );
	}

	private function openForm(): string {
		return Html::openElement( 'form', [
				'id' => 'templateedit',
				'action' => $this->getPageTitle()->getLocalURL(),
				'method' => 'post',
			] ) .
			Html::hidden( 'title', $this->getPageTitle()->getPrefixedText() ) .
			$this->tokenField();
	}

	/* ---------- Forms ---------- */

	private function showStartingForm() {
		$out = $this->getOutput();
		if ( $this->templatename !== '' ) {
			$out->addWikiTextAsContent(
				$this->msg( 'templateedit-createwithtemplate', $this->templatename )->text() );
		}
		$out->addHTML(
			$this->openForm() .
			Html::hidden( 'templatename', $this->templatename ) .
			Html::hidden( 'articleautomatic', $this->articleautomatic ) .
			Html::hidden( 'newpage', $this->newpage ) .
			Html::element( 'p', [], $this->msg( 'templateedit-showstartingform' )->text() ) .
			Html::input( 'article',
				$this->article !== '' ? $this->article : $this->articleprefix,
				'text', [ 'size' => 50 ] ) .
			' ' .
			Html::submitButton( $this->msg( 'templateedit-continue' )->text() ) .
			Html::closeElement( 'form' )
		);
	}

	private function showSelectTemplateForm( Title $title, string $source ) {
		$out = $this->getOutput();
		$templates = TemplateEditParser::getTemplates( $source );
		$out->addWikiTextAsContent( '[[:' . $title->getPrefixedText() . ']]' );

		$html = $this->openForm() .
			Html::submitButton( $this->msg( 'templateedit-continue' )->text() ) .
			Html::hidden( 'article', $title->getPrefixedText() ) .
			Html::element( 'p', [], $this->msg( 'templateedit-showselecttemplateform' )->text() );

		foreach ( $templates as $i => $tpl ) {
			$id = 'templateedit-template-' . $i;
			$html .= Html::radio( 'template', $i === 0, [
					'value' => (string)$i,
					'id' => $id,
					'style' => 'margin-left:' . (int)$tpl['level'] . 'em;',
				] ) .
				Html::rawElement( 'label', [ 'for' => $id ],
					Html::element( 'b', [], $tpl['name'] ) .
					' (' . htmlspecialchars( $tpl['source'] ) . '...)'
				) .
				Html::element( 'br' );
		}

		$html .= Html::submitButton( $this->msg( 'templateedit-continue' )->text() ) .
			Html::closeElement( 'form' );
		$out->addHTML( $html );
	}

	private function getTemplateDefinitions( $template ): array {
		$this->deleteold = true;
		$title = Title::newFromText(
			$this->msg( 'templateedit-templateeditortitle', $template )->inContentLanguage()->text() );
		if ( $title && $title->exists() ) {
			$wikiPage = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
			$source = $this->getPageText( $wikiPage );
			$fields = [];
			foreach ( explode( '|', $source ) as $part ) {
				$part = trim( $part );
				if ( $part === '' ) {
					continue;
				}
				$explode = explode( '=', $part, 2 );
				$params = array_pad( explode( '!', $explode[1] ?? 'TEXT!!!', 6 ), 6, '' );
				$params = array_map( static fn ( $p ) => trim( strip_tags( $p ) ), $params );
				$fields[trim( $explode[0] )] = [
					'type' => $params[0],
					'must' => $params[1] === 'MUST',
					'description' => $params[2],
					'picklist' => $params[3],
					'default' => $params[4],
					'migration' => $params[5],
				];
			}
			return $fields;
		}
		$this->deleteold = false;
		return [
			$this->msg( 'templateedit-noeditor' )->text() => [
				'type' => 'TITLE', 'must' => false, 'description' => '',
				'picklist' => '', 'default' => '', 'migration' => '',
			],
		];
	}

	private function addInput( $out, $name, array $def, $value, $style ) {
		$techname = 'Field' . str_replace( ' ', '', $name );
		if ( $def['type'] === 'TITLE' ) {
			$out->addHTML(
				'<tr><td colspan="2" class="dunkel" style="border-bottom:1px solid gray;">' .
				Html::element( 'h3', [], (string)$name ) .
				'</td></tr>'
			);
			return;
		}
		$must = '';
		if ( $def['must'] ) {
			$must = '<span style="color:red;">' . $this->msg( 'templateedit-mustfield' )->escaped() . '</span> ';
		}
		$out->addHTML( '<tr><td style="border-bottom:1px solid gray;"><b>' . htmlspecialchars( (string)$name ) . ':</b><br/>' );
		$out->addWikiTextAsContent( trim( $must . $def['description'] ) );
		$out->addHTML( '</td><td style="border-bottom:1px solid gray;">' );

		$inputStyle = 'width: 95%;' . $style;

		if ( $def['type'] === 'PICK' ) {
			$html = Html::openElement( 'select', [ 'name' => $techname, 'size' => '1', 'style' => $inputStyle ] );
			foreach ( explode( ';', $def['picklist'] ) as $pick ) {
				$attribs = $pick === trim( $value ) ? [ 'selected' => true ] : [];
				$html .= Html::element( 'option', $attribs, $pick );
			}
			$out->addHTML( $html . Html::closeElement( 'select' ) );
		}

		if ( $def['type'] === 'TEXTAREA' ) {
			$out->addHTML( Html::textarea( $techname, $value,
				[ 'cols' => 50, 'rows' => 5, 'style' => $inputStyle ] ) );
		}

		if ( in_array( $def['type'], [ 'TEXT', 'COORDS', 'POLYS', 'LINK', 'LINKNONS', 'NUMBER' ], true ) ) {
			$newvalue = $value;
			if ( $def['type'] === 'COORDS' ) {
				$newvalue = preg_replace( '%([0-9\-]*)\s*;\s*([0-9\-]*)\s*;\s*%', '$1 $2, ', $value );
				$newvalue = preg_replace( '%;%', ' ', $newvalue );
			}
			if ( $def['type'] === 'POLYS' ) {
				$newvalue = preg_replace( '%([0-9\-]*)\s*;\s*([0-9\-]*)\s*;\s*%', '$1, $2, ', $value );
				$newvalue = preg_replace( '%;%', ',', $newvalue );
			}
			if ( $def['type'] === 'LINK' ) {
				$newvalue = preg_replace( '%\[\[([^:\|\]]*:|)([^\|\]]+)(\|[^\]]*|)\]\]%', '$1$2', $value );
			}
			if ( $def['type'] === 'LINKNONS' ) {
				$newvalue = preg_replace( '%\[\[([^:\|\]]*:|)([^\|\]]+)(\|[^\]]*|)\]\]%', '$2', $value );
			}
			if ( $def['type'] === 'NUMBER' ) {
				$newvalue = preg_replace( '%[^\d]%', '', $value );
			}
			$out->addHTML( Html::input( $techname, $newvalue, 'text',
				[ 'size' => 250, 'style' => $inputStyle ] ) );
		}

		if ( $def['type'] === 'OLD' ) {
			$out->addHTML(
				Html::check( 'Remove' . $techname, (bool)$this->deleteold,
					[ 'id' => 'Remove' . $techname, 'value' => '1' ] ) .
				'&nbsp;' .
				Html::label( $this->msg( 'templateedit-remove' )->text(), 'Remove' . $techname ) .
				Html::input( $techname, $value, 'text',
					[ 'size' => 250, 'style' => 'width: 95%; background-color:#ff7f7f;' . $style ] )
			);
		}
		$out->addHTML( '</td></tr>' );
	}

	private function indexParams( array $templateparts ): array {
		$indexed = [];
		foreach ( $templateparts['params'] as $param ) {
			$indexed[$param['name']] = [ 'value' => $param['value'], 'used' => false ];
		}
		return $indexed;
	}

	private function showEditForm( Title $title, string $source, int $index ) {
		$out = $this->getOutput();
		$templateparts = TemplateEditParser::getTemplateParts( $source, $index );
		$definitions = $this->getTemplateDefinitions( $templateparts['template'] );
		$out->addWikiTextAsContent( $this->msg( 'templateedit-editformintro',
			$title->getPrefixedText(), $templateparts['template'] )->text() );
		$out->addHTML(
			$this->openForm() .
			Html::submitButton( $this->msg( 'templateedit-save' )->text() ) .
			Html::hidden( 'article', $title->getPrefixedText() ) .
			Html::hidden( 'template', (string)$index ) .
			Html::hidden( 'save', '1' ) .
			Html::element( 'p', [], $this->msg( 'templateedit-showeditform' )->text() ) .
			Html::openElement( 'table', [ 'style' => 'border-collapse:collapse;' ] )
		);

		$indexedtp = $this->indexParams( $templateparts );
		foreach ( $definitions as $name => $def ) {
			if ( isset( $indexedtp[$name] ) ) {
				$value = $indexedtp[$name]['value'];
				$indexedtp[$name]['used'] = true;
				$background = '';
			} else {
				$value = $def['default'];
				$def['description'] .= ' ' . $this->msg( 'templateedit-fieldundefined' )->text();
				$background = 'background-color:#ffff7f;';
			}
			if ( $def['migration'] !== '' ) {
				foreach ( explode( ';', $def['migration'] ) as $mig ) {
					if ( array_key_exists( $mig, $indexedtp ) ) {
						$value .= ' ' . $indexedtp[$mig]['value'];
					}
				}
				$value = trim( $value );
			}
			$this->addInput( $out, $name, $def, $value, $background );
		}

		$this->addInput( $out, $this->msg( 'templateedit-oldfieldstitle' )->text(),
			[ 'type' => 'TITLE', 'must' => false, 'description' => '', 'picklist' => '' ], '', '' );
		foreach ( $indexedtp as $name => $field ) {
			if ( !$field['used'] ) {
				$def = [ 'type' => 'OLD', 'must' => false,
					'description' => $this->msg( 'templateedit-oldfield' )->text(), 'picklist' => '' ];
				$this->addInput( $out, $name, $def, $field['value'], '' );
			}
		}

		$out->addHTML(
			Html::closeElement( 'table' ) .
			Html::submitButton( $this->msg( 'templateedit-save' )->text() ) .
			Html::closeElement( 'form' )
		);
	}

	private function showSavedMessage( Title $title, string $source, int $index, $wikiPage ) {
		$request = $this->getRequest();
		$out = $this->getOutput();
		$templateparts = TemplateEditParser::getTemplateParts( $source, $index );
		$definitions = $this->getTemplateDefinitions( $templateparts['template'] );
		$indexedtp = $this->indexParams( $templateparts );

		foreach ( $definitions as $name => $def ) {
			$techname = 'Field' . str_replace( ' ', '', $name );
			$definitions[$name]['value'] = $request->getText( $techname );
			if ( isset( $indexedtp[$name] ) ) {
				$indexedtp[$name]['used'] = true;
			}
		}
		foreach ( $indexedtp as $name => $field ) {
			$techname = 'Field' . str_replace( ' ', '', $name );
			if ( !$field['used'] && $request->getText( 'Remove' . $techname ) !== '1' ) {
				$definitions[$name] = [
					'type' => 'OLD', 'must' => false,
					'description' => $this->msg( 'templateedit-oldfield' )->text(), 'picklist' => '',
					'value' => $request->getText( $techname ),
				];
			}
		}

		$insert = $templateparts['template'];
		$i = 1;
		foreach ( $definitions as $name => $def ) {
			if ( $def['type'] !== 'TITLE' ) {
				if ( (string)$name === (string)$i ) {
					$insert .= '|' . $def['value'];
				} else {
					if ( $i === 1 ) {
						$insert .= "\n";
					}
					$insert .= '|' . $name . '=' . $def['value'] . "\n";
				}
				$i++;
			}
		}

		$newsource = TemplateEditParser::replaceTemplate( $source, $index, $insert );
		$summary = $this->msg( 'templateedit-templateedited', $templateparts['template'] )->text();
		if ( !$this->savePage( $wikiPage, $newsource, $summary ) ) {
			return;
		}
		$out->addWikiTextAsContent( '[[:' . $title->getPrefixedText() . ']]' );
		$out->addHTML( Html::element( 'p', [], $this->msg( 'templateedit-articlesaved' )->text() ) );
	}

	private function showCreatedMessage( Title $title ) {
		$out = $this->getOutput();
		$out->addWikiTextAsContent( '[[:' . $title->getPrefixedText() . ']]' );
		$out->addHTML( Html::element( 'p', [], $this->msg( 'templateedit-articlesaved' )->text() ) );
	}
}
