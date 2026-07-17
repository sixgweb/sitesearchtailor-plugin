<?php

namespace Sixgweb\SiteSearchTailor\Classes\Providers;

use Cms\Classes\Controller;
use October\Rain\Database\Collection;
use OFFLINE\SiteSearch\Classes\Result;
use System\Facades\System;
use Tailor\Classes\BlueprintIndexer;
use Tailor\Models\EntryRecord;

use Offline\SiteSearch\Classes\Providers\TailorResultsProvider as TailorResultsProviderBase;

class TailorResultsProvider extends TailorResultsProviderBase
{
    public function search()
    {
        if (!$this->isEnabled()) {
            return $this;
        }

        if (!class_exists('System') || version_compare(System::VERSION, '3', '<')) {
            return $this;
        }

        $controller = Controller::getController() ?? new Controller();
        $sections = BlueprintIndexer::instance()->listSections();

        foreach ($sections as $section) {
            if (!$section->siteSearch) {
                continue;
            }

            $query = EntryRecord::inSection($section->handle);

            $blueprint = $query->getFieldsetDefinition();

            $fields = array_wrap($blueprint->getAllFields());
            $fields['title'] = [];

            $searchFields = $section->siteSearch['searchFields'] ?? [];
            foreach ($searchFields as $key => $field) {
                if (strpos($field, '.') !== false) {
                    $parts = explode('.', $field);
                    $index = array_shift($parts);
                    $searchFields[$index] = $parts;
                } else {
                    $searchFields[$field] = $field;
                }

                unset($searchFields[$key]);
            }

            $resultFields = $section->siteSearch['resultFields'] ?? [];

            // If no field matched, we want to return no results.
            $hasMatchingField = false;

            $query
                ->applyPublishedStatus()
                ->where(function ($q) use ($fields, $searchFields, &$hasMatchingField) {
                    foreach ($fields as $field => $_) {

                        if (!in_array($field, $searchFields, true) && !array_key_exists($field, $searchFields)) {
                            continue;
                        }

                        $hasMatchingField = true;

                        //$q->orWhere($field, 'like', "%{$this->query}%");
                        if (is_array($searchFields[$field])) {
                            foreach ($searchFields[$field] as $relationField) {
                                $q->orWhereHas($field, function ($q) use ($relationField) {
                                    $q->whereRaw("LOWER(content_value->'$.{$relationField}') like ?", ["%" . strtolower($this->query) . "%"]);
                                });
                            }
                        } else {
                            $q->orWhere($field, 'like', "%{$this->query}%");
                        }
                    }
                })
                ->when(!$hasMatchingField, fn($q) => $q->whereRaw("1 = 0"))
                ->get()
                ->each(function ($item) use ($section, $controller, $resultFields) {
                    $urlParams = collect($section->siteSearch['urlParams'] ?? [])
                        ->mapWithKeys(function ($param, $key) use ($item) {
                            $resolvedParam = $param;
                            if (starts_with($param, '$')) {
                                $resolvedParam = $item->{str_replace('$', '', $param)};
                            }

                            return [$key => $resolvedParam];
                        })
                        ->toArray();

                    $urlResolver = $section->siteSearch['urlResolver'] ?? '';
                    if ($urlResolver && is_callable($urlResolver)) {
                        $url = $urlResolver($controller, $item, $section);
                    } else {
                        $url = $controller->pageUrl(
                            $section->siteSearch['pageName'] ?? '',
                            $urlParams
                        );
                    }

                    $resultFieldTitle = array_get($resultFields, 'title', 'title');
                    $resultFieldText = array_get($resultFields, 'text', '');

                    $title = $item->{$resultFieldTitle};
                    $text = '';

                    if ($resultFieldText) {
                        $text = $item->{$resultFieldText};
                    }

                    $relevance = mb_stripos($title, $this->query) !== false ? 2 : 1;

                    $provider = $section->siteSearch['providerBadge'] ?? '';

                    $result = new Result($this->query, $relevance, $provider);
                    $result->setTitle($title);
                    $result->setText($text);
                    $result->setUrl($url);
                    $result->setModel($item);
                    $result->setMeta($item->attributesToArray());

                    if ($thumbFrom = ($section->siteSearch['thumbFrom'] ?? '')) {
                        $thumb = $item->{$thumbFrom};

                        if ($thumb instanceof Collection) {
                            $thumb = $thumb->first();
                        }

                        if (is_array($thumb) && count($thumb) > 0) {
                            $thumb = $thumb[0];
                        }

                        if ($thumb) {
                            $result->setThumb($thumb);
                        }
                    }

                    $this->addResult($result);
                });
        }

        return $this;
    }

    public function searchRemoved()
    {
        if (!class_exists('System') || version_compare(System::VERSION, '3', '<')) {
            return $this;
        }

        $controller = Controller::getController() ?? new Controller();
        $sections = BlueprintIndexer::instance()->listSections();

        foreach ($sections as $section) {
            if (!$section->siteSearch) {
                continue;
            }

            $query = EntryRecord::inSection($section->handle);
            $clone = $query;

            $fields = [];

            $blueprint = $query->getBlueprintAttribute();

            if (isset($blueprint->attributes['groups'])) {
                foreach ($blueprint->attributes['groups'] as $group) {
                    $fields += $group['fields'];
                }
            } elseif (isset($blueprint->attributes['fields'])) {
                $fields = $blueprint->attributes['fields'];
            }

            if (count($fields) === 0) {
                continue;
            }

            $searchFields = $section->siteSearch['searchFields'] ?? [];
            $resultFields = $section->siteSearch['resultFields'] ?? [];
            $repeaterGroups = $section->siteSearch['searchRepeaterGroups'] ?? [];

            if (!empty($repeaterGroups)) {
                foreach ($repeaterGroups as $relation => $repeaterGroup) {
                    if (!$clone->hasRelation($relation)) {
                        unset($repeaterGroups[$relation]);
                    }
                }
            }

            $query
                ->applyPublishedStatus()
                ->where(function ($q) use ($fields, $searchFields, $repeaterGroups) {
                    foreach ($fields as $field => $definitions) {
                        if (!in_array($field, $searchFields, true)) {
                            continue;
                        }
                        if (strpos($field, '.') !== false) {
                            exit('here');
                            $q->orWhereHas(str_after($field, '.'), function ($q) use ($field) {
                                $q->where('content_value', 'like', "%{$this->query}%");
                            });
                        } else {
                            $q->orWhere($field, 'like', "%{$this->query}%");
                        }
                    }
                    foreach ($repeaterGroups as $relation => $repeaterGroup) {
                        $q->orWhereHas($relation, function ($q) use ($repeaterGroup) {
                            $q->where('content_group', $repeaterGroup);
                            $q->where('content_value', 'like', "%{$this->query}%");
                        });
                    }
                })
                ->get()
                ->each(function ($item) use ($section, $controller, $resultFields) {
                    $urlParams = collect($section->siteSearch['urlParams'] ?? [])
                        ->mapWithKeys(function ($param, $key) use ($item) {
                            $resolvedParam = $param;
                            if (starts_with($param, '$')) {
                                $resolvedParam = $item->{str_replace('$', '', $param)};
                            }

                            return [$key => $resolvedParam];
                        })
                        ->toArray();

                    $urlResolver = $section->siteSearch['urlResolver'] ?? '';
                    if ($urlResolver && is_callable($urlResolver)) {
                        $url = $urlResolver($controller, $item, $section);
                    } else {
                        $url = $controller->pageUrl(
                            $section->siteSearch['pageName'] ?? '',
                            $urlParams
                        );
                    }

                    $resultFieldTitle = array_get($resultFields, 'title', 'title');
                    $resultFieldText = array_get($resultFields, 'text', '');
                    $resultFieldRepeaterGroups = array_get($resultFields, 'textRepeaterGroups', '');

                    $title = $item->{$resultFieldTitle};
                    $text = '';

                    if ($resultFieldText) {
                        $text = $item->{$resultFieldText};
                    }

                    if ($resultFieldRepeaterGroups) {
                        foreach ($resultFieldRepeaterGroups as $relation => $repeaterGroup) {
                            if (!$item->hasRelation($relation)) {
                                continue;
                            }
                            $group = key($repeaterGroup);
                            $value = $repeaterGroup[$group];
                            $item->{$relation}->where('content_group', $group)->each(function ($item) use ($value, &$text) {
                                $text .= $item->{$value};
                            });
                        }
                    }

                    $relevance = mb_stripos($title, $this->query) !== false ? 2 : 1;

                    $provider = $section->siteSearch['providerBadge'] ?? '';

                    if ($title && $url) {
                        $result = new Result($this->query, $relevance, $provider);
                        $result->title = $title;
                        $result->text = $text ?? '';
                        $result->url = $url ?? '';

                        $this->addResult($result);
                    }
                });
        }

        return $this;
    }
}
