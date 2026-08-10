<?php
/**
 * Reads a sitemap index (Yoast, core wp-sitemap) or a plain urlset and
 * returns every page URL. Ported from the proven intranet crawler pattern:
 * child sitemaps are fetched one level deep (the sitemap protocol forbids an
 * index referencing another index), with a per-child report so a failed
 * child (count 0) is visible instead of silently shrinking the inventory.
 *
 * Locale-prefixed sitemaps on multilingual sites are just more children of
 * the index, so every locale's long tail — exactly what goes cold — is
 * ingested the same way.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Sitemap → URL entries.
 */
class Sitemap_Reader {

	const SITEMAP_NS         = 'http://www.sitemaps.org/schemas/sitemap/0.9';
	const MAX_CHILD_SITEMAPS = 200;

	/**
	 * Per-sitemap URL counts from the last entries() call. Zero marks a
	 * child that failed to fetch or parse.
	 *
	 * @var array<int,array{url:string,count:int}>
	 */
	private $report = array();

	/**
	 * Fetch a sitemap (index or urlset) and return all page entries.
	 *
	 * @param string $sitemap_url Absolute sitemap URL.
	 * @return array<int,array{url:string,lastmod:string|null,sitemap_type:string|null}>
	 */
	public function entries( $sitemap_url ) {
		$this->report = array();

		$xml = $this->fetch_xml( $sitemap_url );
		if ( null === $xml ) {
			return array();
		}

		if ( 'sitemapindex' === $xml->getName() ) {
			$entries  = array();
			$children = 0;

			foreach ( $this->children_of( $xml, 'sitemap' ) as $sitemap ) {
				if ( ++$children > self::MAX_CHILD_SITEMAPS ) {
					break;
				}

				$location = $this->text_of( $sitemap, 'loc' );
				if ( null === $location ) {
					continue;
				}

				$child          = $this->fetch_xml( $location );
				$child_entries  = null !== $child ? $this->urlset_entries( $child, $this->type_from( $location ) ) : array();
				$this->report[] = array(
					'url'   => $location,
					'count' => count( $child_entries ),
				);
				$entries        = array_merge( $entries, $child_entries );
			}

			return $entries;
		}

		$entries      = $this->urlset_entries( $xml, $this->type_from( $sitemap_url ) );
		$this->report = array(
			array(
				'url'   => $sitemap_url,
				'count' => count( $entries ),
			),
		);

		return $entries;
	}

	/**
	 * Per-child breakdown of the last entries() call.
	 *
	 * @return array<int,array{url:string,count:int}>
	 */
	public function report() {
		return $this->report;
	}

	/**
	 * The content type a child sitemap covers, from its filename:
	 * post-sitemap.xml → post, product-sitemap2.xml → product.
	 *
	 * @param string $sitemap_url Child sitemap URL.
	 * @return string|null
	 */
	private function type_from( $sitemap_url ) {
		$basename = strtolower( basename( (string) wp_parse_url( $sitemap_url, PHP_URL_PATH ) ) );

		if ( preg_match( '/^(.+?)-sitemap\d*\.xml$/', $basename, $m ) ) {
			return $m[1];
		}
		// Core format: wp-sitemap-posts-post-1.xml → posts-post.
		if ( preg_match( '/^wp-sitemap-(.+?)(?:-\d+)?\.xml$/', $basename, $m ) ) {
			return $m[1];
		}

		return null;
	}

	/**
	 * Extract url entries from a urlset.
	 *
	 * @param \SimpleXMLElement $xml          Parsed urlset.
	 * @param string|null       $sitemap_type Type tag for these entries.
	 * @return array<int,array{url:string,lastmod:string|null,sitemap_type:string|null}>
	 */
	private function urlset_entries( $xml, $sitemap_type ) {
		$entries = array();

		foreach ( $this->children_of( $xml, 'url' ) as $url ) {
			$location = $this->text_of( $url, 'loc' );
			if ( null === $location ) {
				continue;
			}

			$entries[] = array(
				'url'          => $location,
				'lastmod'      => $this->text_of( $url, 'lastmod' ),
				'sitemap_type' => $sitemap_type,
			);
		}

		return $entries;
	}

	/**
	 * Fetch + parse one sitemap document.
	 *
	 * Goes through the primer's own transport (Requester), so the
	 * loopback/TLS configuration applies to sitemap reads too — the
	 * inventory source must not be edge-cached, bot-challenged or blocked
	 * when the prime requests themselves wouldn't be.
	 *
	 * @param string $url Sitemap URL.
	 * @return \SimpleXMLElement|null
	 */
	private function fetch_xml( $url ) {
		$result = Requester::fetch( $url, Primer_Settings::all(), true );

		if ( 200 !== $result['status'] || null === $result['body'] ) {
			return null;
		}

		$xml = @simplexml_load_string( $result['body'] ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged

		return false === $xml ? null : $xml;
	}

	/**
	 * Children of a node by name, tolerating both namespaced and bare markup.
	 *
	 * @param \SimpleXMLElement $xml  Parent node.
	 * @param string            $name Child element name.
	 * @return array<int,\SimpleXMLElement>
	 */
	private function children_of( $xml, $name ) {
		$namespaced = $xml->children( self::SITEMAP_NS );
		$children   = count( $namespaced->{$name} ) > 0 ? $namespaced->{$name} : $xml->{$name};

		return iterator_to_array( $children, false );
	}

	/**
	 * Trimmed text content of a named child, or null when absent/empty.
	 *
	 * @param \SimpleXMLElement $element Parent node.
	 * @param string            $name    Child element name.
	 * @return string|null
	 */
	private function text_of( $element, $name ) {
		$namespaced = $element->children( self::SITEMAP_NS );
		$value      = isset( $namespaced->{$name}[0] ) ? (string) $namespaced->{$name}[0] : ( isset( $element->{$name}[0] ) ? (string) $element->{$name}[0] : '' );
		$value      = trim( $value );

		return '' !== $value ? $value : null;
	}
}
