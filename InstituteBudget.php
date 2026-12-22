<?php
namespace Vanderbilt\InstituteBudget;
use ExternalModules\ExternalModules;

require __DIR__ . '/vendor/autoload.php';
class InstituteBudget extends \ExternalModules\AbstractExternalModule {
    
    
    private $moduleName = 'Budget Module';
    // determine name of study intake form instrument
    private $study_intake_form_name = 'trial_budget_information';
    private $summary_review_instrument;
    private $budget_table_instrument;
    private $procedures_instrument;
    // record data cache for getScheduleRecordData
    private $sched_record_data;

    private $priceCheckerApi;
    
    // set label pattern (to convert raw values to label values)
    private $label_pattern = "/(\d+),?\s?(.+?)(?=\x{005c}\x{006E}|$)/";
	
    public function initialize() {
        
        $pid = $this->getProjectId();
        if (empty($pid)) {
            $this->log('Error: Institute Budget Module can\'t be initialized without a project ID');
            exit(1);
        }
        
        $this->getBudgetForm();
        $this->getSummaryForm();
    }
    
    public function getMetadataCache() {
        if (empty($this->metadata)) {
            $pid            = $this->getProjectId();
            $this->metadata = $this->getMetadata($pid);
        }
        
        return $this->metadata;
    }
    
    public function getSettingFieldForm($fieldSetting) {
        $form = '';
        $field = $this->getProjectSetting($fieldSetting);
        $this->getMetadataCache();
        if (isset($this->metadata[$field])) {
            $form = $this->metadata[$field]['form_name'];
        }
        
        return $form;
    }
    
    public function getBudgetForm() {
        if (empty($this->budget_table_instrument)){
            $this->budget_table_instrument = $this->getSettingFieldForm('budget_table_field');
        }
        
        return $this->budget_table_instrument;
    }
    
    public function getProceduresForm() {
        if (empty($this->procedures_instrument)){
            $this->procedures_instrument = $this->getProjectSetting('procedures_instrument');
        }
        
        return $this->procedures_instrument;
    }
    
    public function getSummaryForm() {
        if (empty($this->summary_review_instrument)){
            $this->summary_review_instrument = $this->getSettingFieldForm('summary_review_field');
        }
        return $this->summary_review_instrument;
    }
    
	public function getScheduleDataFields() {
		if (!$this->scheduleDataFields) {
			$fields = ['arms', 'proc'];
			for ($arm = 1; $arm <= 5; $arm++) {
				$fields[] = "arm_name_$arm";
				$fields[] = "visits_in_arm_$arm";
			}
            for ($personCost = 1; $personCost <= 4; $personCost++) {
                $fields[] = "cost_pc_$personCost";
            }
			for ($proc = 1; $proc <= 100; $proc++) {
				$fields[] = "procedure$proc";
				$fields[] = "cost$proc";
				$fields[] = "cpt$proc";
				$fields[] = "rtc_$proc";
				$fields[] = "comments_$proc";
			}
			$this->scheduleDataFields = $fields;
		}
		return $this->scheduleDataFields;
	}
	
	public function getScheduleRecordData() {
		if ($this->sched_record_data) {
			return $this->sched_record_data;
		} elseif ($rid = is_numeric($_GET['rid']) ? $_GET['rid'] : null) {
			// fetch, cache, return record data
			$fields = $this->getScheduleDataFields();
			$this->sched_record_data = json_decode(\REDCap::getData('json', $rid, $fields), true)[0];
		} else {
			throw new \Exception("The ".$this->moduleName." couldn't determine the record ID to fetch record data with");
		}
		return $this->sched_record_data;
	}
	
	public function getArms() {
		$data = $this->getScheduleRecordData();
		$arms = [];
		if ($arm_count = $data['arms']) {
			for ($arm_i = 1; $arm_i <= $arm_count; $arm_i++) {
				// visits have no names, only a count
				$arms[] = [
					"name" => $data["arm_name_$arm_i"],
					"visit_count" => (int)$data["visits_in_arm_$arm_i"]
				];
			}
		}
		return $arms;
	}
	
	public function getProcedures() {
		$data = $this->getScheduleRecordData();
		$procedures = [];
		if ($proc_count = $data['proc']) {
			for ($proc_i = 1; $proc_i <= $proc_count; $proc_i++) {
				$proc_field_name = "procedure$proc_i";
				$proc_name = $data[$proc_field_name];
				$procedures[] = [
					"name" => $proc_name,
					"cost" => $data["cost$proc_i"],
					"cpt" => $data["cpt$proc_i"],
					"routine_care_procedure_form" => $data["rtc_$proc_i"],
					"comment" => $data["comments_$proc_i"]
				];
			}
		}
		
		return $procedures;
	}
    
    public function getEffortCosts() {
        $data = $this->getScheduleRecordData();
        $efforts = [];
        for ($effort = 1; $effort <= 4; $effort++) {
            $effort_field_name = "cost_pc_$effort";
            $effort_name = $this->getFieldLabel($effort_field_name);
            $efforts[] = [
                "name" => $effort_name,
                "cost" => $data[$effort_field_name]
            ];
        }
        
        return $efforts;
    }
	
	public function getBudgetTableData($record) {
		// get Schedule of Event (CC Budget table) data
		$budget_table_field = $this->getProjectSetting('budget_table_field');
		$params = [
            "project_id" => $this->getProjectId(),
			"records" => $record,
			"fields" => $budget_table_field,
			"return_format" => 'json'
		];
		$data = json_decode(\REDCap::getData($params), true);
		
		if (empty($data)) {
			return [];
		}
		
		return $data[0][$budget_table_field];
	}

	/*
	 * Schedule of Events (SoE) storage
	 * Each arm is one module log entry, since a field value is capped at 64 KB. An arm holds:
	 * name, visit_count (visits have no names), procedures and efforts (row names),
	 * procedure_counts and effort_counts ([row][visit]), totals ([visit][SOE_TOTAL_KEYS])
	 * Rows are matched to the instruments by name, so renamed or removed procedures lose their counts
	 */
	const SOE_LOG_MESSAGE = 'soe_arm';
	const SOE_TOTAL_KEYS = ['procedure_total', 'effort_total', 'total', 'idc_percent', 'idc_total'];

	public function getSoeArms($record) {
		$arms = [];
		$result = $this->queryLogs("SELECT arm, soe_data WHERE record = ? AND message = ?", [$record, self::SOE_LOG_MESSAGE]);
		while ($row = $result->fetch_assoc()) {
			$arms[(int)$row['arm']] = json_decode($row['soe_data'], true);
		}
		if (!empty($arms)) {
			ksort($arms);
			return array_values($arms);
		}

		// not migrated yet, so read the old schedule of events field
		$legacy = $this->getBudgetTableData($record);
		if (!is_string($legacy) || $legacy === '') {
			return [];
		}
		$legacy = json_decode($legacy, true);
		if (empty($legacy['arms'])) {
			// empty, or cut off at the field size limit
			return [];
		}
		return $this->convertLegacySoe($legacy);
	}

	private function convertLegacySoe($legacy) {
		$procedures = array_column($legacy['procedures'] ?? [], 'name');
		$efforts = array_column($legacy['efforts'] ?? [], 'name');
		$arms = [];
		foreach ($legacy['arms'] as $legacy_arm) {
			$arm = [
				'name' => $legacy_arm['name'] ?? '',
				'visit_count' => 0,
				'procedures' => $procedures,
				'efforts' => $efforts,
				'procedure_counts' => array_fill(0, count($procedures), []),
				'effort_counts' => array_fill(0, count($efforts), []),
				'totals' => [],
				// tells the SoE page to save every arm, which moves the record to the log
				'legacy' => true
			];
			foreach ($legacy_arm['visits'] as $visit) {
				// visits are 1-based, index 0 is empty
				if (empty($visit)) {continue;}
				$arm['visit_count']++;
				$proc_map = array_column($visit['procedure_counts'] ?? [], 'count', 'name');
				foreach ($procedures as $row => $name) {
					$arm['procedure_counts'][$row][] = $proc_map[$name] ?? 0;
				}
				$effort_map = array_column($visit['effort_counts'] ?? [], 'count', 'name');
				foreach ($efforts as $row => $name) {
					$arm['effort_counts'][$row][] = $effort_map[$name] ?? 0;
				}
				$totals = [];
				foreach (self::SOE_TOTAL_KEYS as $key) {
					$totals[] = (float)($visit['summary_totals'][$key] ?? 0);
				}
				$arm['totals'][] = $totals;
			}
			$arms[] = $arm;
		}
		return $arms;
	}

	// $arms is keyed by arm number (1-based), only the arms that changed
	public function saveSoeArms($record, $arms, $arm_count) {
		foreach ($arms as $arm_num => $arm) {
			unset($arm['legacy']);
			$this->removeLogs("record = ? AND message = ? AND arm = ?", [$record, self::SOE_LOG_MESSAGE, $arm_num]);
			$this->log(self::SOE_LOG_MESSAGE, [
				'record' => $record,
				'arm' => $arm_num,
				'soe_data' => json_encode($arm)
			]);
		}

		// remove arms that were deleted
		$result = $this->queryLogs("SELECT arm WHERE record = ? AND message = ?", [$record, self::SOE_LOG_MESSAGE]);
		while ($row = $result->fetch_assoc()) {
			if ((int)$row['arm'] > $arm_count) {
				$this->removeLogs("record = ? AND message = ? AND arm = ?", [$record, self::SOE_LOG_MESSAGE, $row['arm']]);
			}
		}

		// the old field isn't read once the log has data, so clear it
		$schedule_field = $this->getProjectSetting('budget_table_field');
		$params = [
			"project_id" => $this->getProjectId(),
			"return_format" => "array",
			"records" => "$record",
			"fields" => [$schedule_field]
		];
		$field_data = \REDCap::getData($params)[$record] ?? [];
		foreach ($field_data as $event_id => $event_data) {
			if (is_array($event_data) && ($event_data[$schedule_field] ?? '') !== '') {
				\REDCap::saveData($this->getProjectId(), 'array', [$record => [$event_id => [$schedule_field => '']]], 'overwrite');
			}
		}
	}

	public function getIdcRate($record) {
		$params = [
			"project_id" => $this->getProjectId(),
			"return_format" => "array",
			"records" => "$record",
			"fields" => ['idc_rate']
		];
		$idc_data = \REDCap::getData($params)[$record] ?? [];
		$idc_data = reset($idc_data);
		return $idc_data['idc_rate'] ?? 0;
	}

	// match the saved SoE rows to the current instruments and recalculate the totals
	public function syncSoeWithInstruments($record) {
		$arms = $this->getSoeArms($record);
		if (empty($arms)) {
			return;
		}

		$_GET['rid'] = $record;
		$this->sched_record_data = null;
		$procedures = $this->getProcedures();
		$efforts = $this->getEffortCosts();
		$idc_rate = (float)$this->getIdcRate($record);

		// routine care procedures cost nothing on the SoE (see refreshProceduresBank in budget.js)
		$proc_costs = [];
		foreach ($procedures as $procedure) {
			$proc_costs[] = $procedure['routine_care_procedure_form'] == '1' ? 0 : (float)$procedure['cost'];
		}
		$effort_costs = array_map(function($effort) {return (float)$effort['cost'];}, $efforts);

		$changed_arms = [];
		foreach ($arms as $arm_i => $arm) {
			$synced = $arm;
			unset($synced['legacy']);
			$visit_count = (int)$arm['visit_count'];
			$synced['procedures'] = array_column($procedures, 'name');
			$synced['efforts'] = array_column($efforts, 'name');
			$synced['procedure_counts'] = $this->matchSoeRows($arm['procedures'], $arm['procedure_counts'], $synced['procedures'], $visit_count);
			$synced['effort_counts'] = $this->matchSoeRows($arm['efforts'], $arm['effort_counts'], $synced['efforts'], $visit_count);

			$synced['totals'] = [];
			for ($v = 0; $v < $visit_count; $v++) {
				$proc_total = 0;
				foreach ($synced['procedure_counts'] as $row => $counts) {
					$proc_total += $counts[$v] * $proc_costs[$row];
				}
				$effort_total = 0;
				foreach ($synced['effort_counts'] as $row => $counts) {
					$effort_total += $counts[$v] * $effort_costs[$row];
				}
				$total = $proc_total + $effort_total;
				$idc = $total * $idc_rate / 100;
				$synced['totals'][] = [$proc_total, $effort_total, $total, $idc, $total + $idc];
			}

			if (!empty($arm['legacy']) || $synced != $arm) {
				$changed_arms[$arm_i + 1] = $synced;
			}
		}

		if (!empty($changed_arms)) {
			$this->saveSoeArms($record, $changed_arms, count($arms));
		}
	}

	// counts for $new_names rows, taken from the saved row with the same name
	private function matchSoeRows($old_names, $old_counts, $new_names, $visit_count) {
		$old_rows = [];
		foreach ($old_names as $row => $name) {
			// first row wins if a name is repeated
			if (!isset($old_rows[$name])) {
				$old_rows[$name] = $row;
			}
		}
		$counts = [];
		foreach ($new_names as $name) {
			$row = $old_rows[$name] ?? null;
			$row_counts = [];
			for ($v = 0; $v < $visit_count; $v++) {
				$row_counts[] = $row === null ? 0 : ($old_counts[$row][$v] ?? 0);
			}
			$counts[] = $row_counts;
		}
		return $counts;
	}

	// names of procedures that have a count in any arm
	public function getSoeCountedProcedures($record) {
		$names = [];
		foreach ($this->getSoeArms($record) as $arm) {
			foreach ($arm['procedure_counts'] as $row => $counts) {
				if (array_sum($counts) > 0) {
					$names[$arm['procedures'][$row]] = true;
				}
			}
		}
		// numeric names become integer keys, so turn them back into strings
		return array_map('strval', array_keys($names));
	}
    
    //TODO Remove or update once we figure out if this feature is staying
	//public function getGoNoGoTableData($record, $instance) {
	//	// get event ID
	//	$event_ids = \REDCap::getEventNames();
	//	$event_id = array_search('Event 1', $event_ids);
	//	if (empty($event_id)) {
	//		throw new \Exception("The ".$this->moduleName." couldn't retrieve Go/No-Go data (empty event_id -- is there an 'Event 1' event for this project?)");
	//	}
	//
	//	$fields = [];
	//	for ($i = 1; $i <= 100; $i++) {
	//		$fields[] = "procedure" . $i . "_sc";
	//		$fields[] = "cost" . $i . "_sc";
	//	}
	//	for ($i = 1; $i <= 5; $i++) {
	//		$fields[] = "arm" . $i . "_decision";
	//		$fields[] = "arm" . $i . "_comments";
	//	}
	//	if (!empty($record)) {
	//		$get_data_params = [
	//			"return_format" => 'array',
	//			"records" => $record,
	//			"fields" => $fields
	//		];
	//		$data = \REDCap::getData($get_data_params);
	//
	//		if (empty($data[$record]['repeat_instances'])) {
	//			throw new \Exception("The ".$this->moduleName." couldn't extract Go/No-Go table data from retrieved record data (repeat_instances empty)");
	//		}
	//
	//		$data = $data[$record]['repeat_instances'];
	//		if (empty($data[$event_id])) {
	//			throw new \Exception("The ".$this->moduleName." couldn't extract Go/No-Go table data from retrieved record data (repeat_instances[event_id] empty)");
	//		}
	//		$data = $data[$event_id][""];
	//		if (empty($data)) {
	//			throw new \Exception("The ".$this->moduleName." couldn't extract Go/No-Go table data from retrieved record data ([event_id][\"\"] missing)");
	//		}
	//
	//		$data = $data[$instance];
	//
	//		if (empty($data)) {
	//			throw new \Exception("The ".$this->moduleName." couldn't extract Go/No-Go table data from retrieved record data (no instance data found)");
	//		}
	//
	//		return $data;
	//	} else {
	//		throw new \Exception("The ".$this->moduleName." couldn't determine the record ID to fetch Go/No-Go table data with");
	//	}
	//}
	
	public function getSummaryReviewData($record) {
		$data = [];
		$rc_data = \REDCap::getData('array', $record);
		// collate field data, prioritizing target instance data set
		$event_id = array_key_first($rc_data[$record]);
		$base_data = $rc_data[$record][$event_id];
        $data['fixed_costs'] = $this->getAdminFeesFromFieldData($base_data);
        $data['personnel_costs'] = $this->getPersonnelCostsFromFieldData($base_data);
		foreach ($base_data as $field_name => $field_data) {
            if (!empty($field_data)) {
                $data[$field_name] = $field_data;
            }
		}
		
		return $data;
	}
    
    /**
     * @param $data | This is a single record from REDCap::getData's array format
     * @return array ['label' => string, 'detail' => string]
     */
    public function getAdminFeesFromFieldData($data) {
        $effortPlacement = [1 => 15, 2 => 45, 3 => 63, 4 => 71];//This is just for ordering where the effort fields fit in
        $fixedCosts = [];
        $fixedCostsToInclude = [];
        $effortAdminsToInclude = [];
        foreach ($data as $field_name => $field_data) {
            if (str_contains($field_name, 'fixedcost') && !str_contains($field_name, '_detail')) {
                if ($field_data[1] == 1) {
                    $fixedCostsToInclude[] = str_replace('fixedcost', '', $field_name);
                }
            } elseif (str_contains($field_name, 'effort_admin_fees') && !empty($field_data)) {
                $effortNum = (int)str_replace('effort_admin_fees_', '', $field_name);
                $effortAdminsToInclude[$effortNum]['field'] = $field_name;
                $effortAdminsToInclude[$effortNum]['after'] = $effortPlacement[$effortNum];
            } elseif (!empty($field_data)) {
                $data[$field_name] = $field_data;
            }
        }
        
        foreach ($fixedCostsToInclude as $i) {
            foreach ($effortAdminsToInclude as $effortNum => $effortAdmin) {
                if ($i > $effortAdmin['after']) {
                    $fixedCosts['eaf_'.$effortNum] = [
                        'label' => $this->getFieldLabel($effortAdmin['field']),
                        'detail' => $data[$effortAdmin['field']]
                    ];
                    unset($effortAdminsToInclude[$effortNum]);
                    break;
                }
            }
            $field1 = 'fixedcost'.$i;
            $field2 = 'fixedcost'.$i.'_detail';
            $fixedCosts[$i] = [
                'label' => $this->getFieldLabel($field1),
                'detail' => $data[$field2]
            ];
        }
        //Catch any leftover effort admin fees
        foreach ($effortAdminsToInclude as $effortNum => $effortAdmin) {
            $fixedCosts['eaf_'.$effortNum] = [
                'label' => $this->getFieldLabel($effortAdmin['field']),
                'detail' => $data[$effortAdmin['field']]
            ];
        }
        
        return $fixedCosts;
    }
    
    /**
     * @param $data | This is a single record from REDCap::getData's array format
     * @return array ['label' => string, 'detail' => string]
     */
    public function getPersonnelCostsFromFieldData($data) {
        $personnelCosts = [];
        foreach ($data as $field_name => $field_data) {
            if (str_starts_with($field_name, 'cost_pc_')) {
                $personnelCosts[] = [
                        'label' => $this->getFieldLabel($field_name),
                        'detail' => $field_data
                ];
            }
        }
        return $personnelCosts;
    }
    
	public function getReconciliationData() {
		// get event ID
		$event_ids = \REDCap::getEventNames();
		$event_id = array_search('Event 1', $event_ids);
		$fields = [
			"institution",
			"institution_ctsa_name",
			"institution_non_ctsa_name",
			"affiliate_ctsa_institution",
			"budget_request_date",
			"consideration",
			"final_gonogo",
			"final_gonogo_comments",
		];
		
		$params = [
			"project_id" => $this->getProjectId(),
			"return_format" => "array",
			"fields" => $fields,
			"events" => $event_id,
			"exportAsLabels" => true
		];
		$records = \REDCap::getData($params);
		if (!$records) {
			return "REDCap couldn't get institution data at this time.";
		}
		
		// tabulate
		$table_data = [];
		
		foreach ($records as $record) {
			$site_array = $record['repeat_instances'][$event_id][''];
			foreach($site_array as $site) {
				$row = [];
				
				// determine site name
				if ($site['institution'] == 500) {
					$row['name'] = $site['affiliate_ctsa_institution'] . " Affiliate: " . $site['institution_ctsa_name'];
				} elseif ($site['institution'] == 999) {
					$row['name'] = "Non-CTSA Site: " . $site['institution_non_ctsa_name'];
				} else {
					$row['name'] = "N/A";
				}
				
				$row['date_of_request'] = $site['budget_request_date'];
				
				if ($site['consideration'] == '0') {
					$row['date_of_response'] = 'Talk to Clint';
				} elseif ($site['consideration'] == '1') {
					$row['date_of_response'] = 'Talk to Clint or use Go/No-Go pending field';
				} else {
					$row['date_of_response'] = "N/A";
				}
				
				$row['decision'] = 'N/A';
				if ($site['final_gonogo'] == '1') {
					$row['decision'] = 'Go';
				} elseif ($site['final_gonogo'] == '2') {
					$row['decision'] = 'No-Go';
				} elseif ($site['final_gonogo'] == '3') {
					$row['decision'] = 'Need More Info';
				}
				$row['decision_comments'] = $site['final_gonogo_comments'];
				
				$table_data[] = $row;
			}
		}
		
		return $table_data;
	}
	
	public function getCCSummaryData() {
		$data = [];
		global $record;
		
		// get STUDY INTAKE FORM data
		$fields_needed = [
			"cc_contact_person_fn",
			"cc_contact_person_ln",
			"cc_email",
			"cc_phone_number",
			"short_name",
			"protocol_synopsis",
			"brief_stud_description",
			"prop_summary_describe2_5f5",
			"number_subjects",
			"study_population",
			"number_sites",
			"funding_source",
			"funding_mechanism",
			"funding_other",
			"institute_center",
			"grant_app_no",
			"funding_opp_announcement",
			"anticipated_budget",
			"funding_duration",
			"site_active_date",
			"support_date",
			"costs_4",
			"costs_5",
			"costs_6"
		];
		
		for ($i = 1; $i <= 5; $i++) {
			$fields_needed[] = "fixedcost$i";
			$fields_needed[] = "fixedcost$i" . "_detail";
		}
		
		$getDataParams = [
			"project_id" => $this->getProjectId(),
			"return_format" => "array",
			"records" => $record,
			"fields" => $fields_needed
		];
		$study_intake_data = \REDCap::getData($getDataParams);
		
		// convert some raw values to label values
		$fields_to_labelize = ['study_population', 'funding_mechanism', 'funding_source', 'institute_center'];
		foreach($fields_to_labelize as $field_name) {
			unset($labels, $matches, $raw_value);
            $metadata = $this->getMetadataCache();
            if (array_key_exists($field_name, $metadata)) {
                preg_match_all($this->label_pattern, $metadata[$field_name]["element_enum"], $matches);
                $labels    = array_map("trim", $matches[2]);
                $raw_value = intval($study_intake_data[$record][$this->getFirstEventId()][$field_name]) - 1;
                // actually replace raw value
                $study_intake_data[$record][$this->getFirstEventId()][$field_name] = $labels[$raw_value];
            }
		}
		
		$data = reset($study_intake_data[$record]);
		
		return $data;
	}
	
	public function showStaticScheduleArms($budget_data, $arms_and_visits_survey_link) {
        $shaded = true;
        $armTotals = [];
		foreach($budget_data['arms'] as $arm_i => $arm) {
            $arm_num = $arm_i+1;
            $totals = ['procedure_total' => 0, 'effort_total' => 0, 'total' => 0, 'idc_percent' => 0, 'idc_total' => 0];
            ?>
            <div>
            <h5 style="margin-left:10px; "><u>ARM <?=$arm_num?></u></h5>
            <table class="cc_rev_table blue_table_headers">
            <thead>
            <tr>
                <th>VISIT</th>
                <th title="TOTAL PROCEDURE COST">TPC <i class="fas fa-info-circle header_info"></i></th>
                <th title="TOTAL EFFORT COST">TEC <i class="fas fa-info-circle header_info"></i></th>
                <th title="TOTAL PROCEDURE COST + TOTAL EFFORT COST">TOTAL <i class="fas fa-info-circle header_info"></i></th>
                <th title="INDIRECT COST = INDIRECT RATE(%) x (TOTAL PROCEDURE COST + TOTAL EFFORT COST)">IDC (<?= $budget_data['idc_rate']; ?>%) <i class="fas fa-info-circle header_info"></i></th>
                <th title="INDIRECT COST + TOTAL PROCEDURE COST + TOTAL EFFORT COST">TOTAL w/IDC <i class="fas fa-info-circle header_info"></i></th>
            </tr>
            </thead>
            <tbody>
            <?php
            foreach ($arm['visits'] as $visit_i => $visit) {
                if (empty($visit)) {continue;}
                
                foreach ($totals as $key => $value) {
                    $totals[$key] = $value + (float)$visit['summary_totals'][$key];
                }
                ?>
                <tr <?= ($shaded ? 'class="shaded"':''); ?>>
                    <td><?= $visit_i ?></td>
                    <td class='currency'><?= self::round2Dec($visit['summary_totals']['procedure_total']) ?></td>
                    <td class='currency'><?= self::round2Dec($visit['summary_totals']['effort_total']) ?></td>
                    <td class='currency'><?= self::round2Dec($visit['summary_totals']['total']) ?></td>
                    <td class='currency'><?= self::round2Dec($visit['summary_totals']['idc_percent']) ?></td>
                    <td class='currency'><?= self::round2Dec($visit['summary_totals']['idc_total']) ?></td>
                </tr>
                <?php
            }
            ?>
                <tr class="arm_total_row">
                    <td>TOTAL</td>
                    <td class='currency'><?= self::round2Dec($totals['procedure_total']) ?></td>
                    <td class='currency'><?= self::round2Dec($totals['effort_total']) ?></td>
                    <td class='currency'><?= self::round2Dec($totals['total']) ?></td>
                    <td class='currency'><?= self::round2Dec($totals['idc_percent']) ?></td>
                    <td class='currency'><?= self::round2Dec($totals['idc_total']) ?></td>
                </tr>
            </tbody>
            </table>
            </div>
            <br/>
            <?php
            $armTotals[$arm_num] = $totals;
		}
        
        return $armTotals;
	}
    
	public function downloadScheduleOfEventsCsv($record) {
		$arms = $this->getSoeArms($record);
		if (empty($arms)) {
			return;
		}
		$idc_rate = $this->getIdcRate($record);

		// procedure info and effort rates come from the instruments, so procedures added after the SoE was saved still show up
		$_GET['rid'] = $record;
		$procedures = $this->getProcedures();
		$effort_costs = array_column($this->getEffortCosts(), 'cost', 'name');

		header('Content-Type: text/csv');
		header("Content-Disposition: attachment; filename=\"schedule_of_events_$record.csv\"");
		$out = fopen('php://output', 'w');

		foreach ($arms as $arm_i => $arm) {
			$arm_num = $arm_i + 1;
			$arm_name = trim($arm['name'] ?? '');
			$arm_label = "ARM $arm_num";
			// only add the arm name if it says more than the arm number
			if ($arm_name !== '' && $arm_name !== (string)$arm_num) {
				$arm_label.= ': ' . $arm_name;
			}
			fputcsv($out, [$arm_label], ',', '"', '');
			
			$visit_headers = [];
			for ($visit_num = 1; $visit_num <= $arm['visit_count']; $visit_num++) {
				$visit_headers[] = "Visit $visit_num";
			}
			$row = array_merge(['Procedure Name', 'CPT Code', 'Unit Cost'], $visit_headers, ['Comments']);
			fputcsv($out, $row, ',', '"', '');

			// SoE rows are matched to the instrument by name
			$proc_rows = array_flip($arm['procedures']);
			foreach ($procedures as $procedure) {
				$proc_row = $proc_rows[$procedure['name']] ?? null;
				$counts = $proc_row === null ? array_fill(0, $arm['visit_count'], 0) : $arm['procedure_counts'][$proc_row];
				$row = array_merge([$procedure['name'], $procedure['cpt'], $procedure['cost']], $counts, [$procedure['comment']]);
				fputcsv($out, $row, ',', '"', '');
			}
			$total_index = array_flip(self::SOE_TOTAL_KEYS);
			// blank cells keep the visit columns lined up under the procedure table's visit headers
			$row = ['Total $$', '', ''];
			foreach ($arm['totals'] as $totals) {
				$row[] = self::round2Dec($totals[$total_index['procedure_total']]);
			}
			fputcsv($out, $row, ',', '"', '');

			fwrite($out, "\n");
			$row = array_merge(['Effort Costs', '', 'Cost per Hour'], $visit_headers);
			fputcsv($out, $row, ',', '"', '');
			foreach ($arm['efforts'] as $effort_row => $effort_name) {
				// effort names are field labels like "Cost (PI)", only keep the role in the parentheses
				$effort_label = preg_match('/\((.+)\)/', $effort_name, $matches) ? $matches[1] : $effort_name;
				$row = [$effort_label, '', $effort_costs[$effort_name] ?? 0];
				foreach ($arm['effort_counts'][$effort_row] as $count) {
					$row[] = number_format((float)$count, 1);
				}
				fputcsv($out, $row, ',', '"', '');
			}
			$row = ['Total Effort $$', '', ''];
			foreach ($arm['totals'] as $totals) {
				$row[] = self::round2Dec($totals[$total_index['effort_total']]);
			}
			fputcsv($out, $row, ',', '"', '');

			fwrite($out, "\n");
			fputcsv($out, ['Costs Summary'], ',', '"', '');
			$summary_rows = [
				'Procedural + Effort = Visit Total' => 'total',
				"IDC ($idc_rate%) x Visit Total = IDC for Visit" => 'idc_percent',
				'IDC for Visit + Visit Total = Total w/IDC' => 'idc_total'
			];
			foreach ($summary_rows as $label => $key) {
				$row = [$label, '', ''];
				foreach ($arm['totals'] as $totals) {
					$row[] = self::round2Dec($totals[$total_index[$key]]);
				}
				fputcsv($out, $row, ',', '"', '');
			}
			
			fwrite($out, "\n");
		}
		
		fclose($out);
	}
    
    public static function round2Dec($number) {
        return number_format(round((float)$number,2), 2, '.', '');
    }
	
	public function showSummarySiteTable($record) {
		$fields = [];
		for ($i = 1; $i <= 50; $i++) {
			$fields[] = "name$i";
			$fields[] = "institution$i";
			$fields[] = "email$i";
			$fields[] = "zip$i";
		}
		$pid = $this->getProjectId();
		$eid = $this->getFirstEventId();
		$params = [
			"project_id" => $pid,
			"return_format" => "array",
			"records" => $record,
			"fields" => $fields,
			"events" => $eid
		];
		
		$site_data = \REDCap::getData($params);
		$site_data = $site_data[$record][$eid];
		?>
		<div>
			<table class='sites_contact_info'>
				<thead>
					<tr>
						<th></th>
						<th>Name of Contact</th>
						<th>Institution Name</th>
						<th>Email Address</th>
						<th>Zip Code</th>
					</tr>
				</thead>
				<tbody>
				<?php
				for ($i = 1; $i <= 50; $i++) {
					?>
					<tr>
						<td><?= "Site $i" ?></td>
						<td><?= $site_data["name$i"] ?></td>
						<td><?= $site_data["institution$i"] ?></td>
						<td><?= $site_data["email$i"] ?></td>
						<td><?= $site_data["zip$i"] ?></td>
					</tr>
					<?php
				}
				?>
				</tbody>
			</table>
		</div>
		<?php
	}
	
//	public function packageStudyIntakeFormAndConvertToPDF($intake_form_html) {
//		// create the intake form html document (by adding html tag, metadata, css, etc.)
//		$html = <<<HEREDOC
//<!DOCTYPE HTML>
//<html>
//	<head>
//		<meta name="googlebot" content="noindex, noarchive, nofollow, nosnippet">
//		<meta name="robots" content="noindex, noarchive, nofollow">
//		<meta name="slurp" content="noindex, noarchive, nofollow, noodp, noydir">
//		<meta name="msnbot" content="noindex, noarchive, nofollow, noodp">
//		<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
//		<meta http-equiv="Cache-Control" content="no-cache">
//		<meta http-equiv="Pragma" content="no-cache">
//		<meta http-equiv="expires" content="0">
//		<meta charset="utf-8">
//		<meta http-equiv="X-UA-Compatible" content="IE=edge">
//		<meta name="viewport" content="width=device-width, initial-scale=1">
//		<title>Budget - Study Intake Form</title>
//		<style>
//HEREDOC;
//		$html .= file_get_contents($this->getUrl("css/cc_summary.css"));
//		$html .= <<<HEREDOC
//		</style>
//	</head>
//	<body>
//		$intake_form_html
//	</body>
//</html>
//HEREDOC;
//		// return $html; - instead of returning html, convert to PDF before sending back
//		$options = new \Dompdf\Options();
//		$options->setIsHtml5ParserEnabled(true);
//		$dompdf = new \Dompdf\Dompdf($options);
//		$dompdf->loadHtml($html);
//
//		// set the paper size and orientation
//		$dompdf->setPaper('A4', 'landscape');
//
//		// Render the HTML as PDF
//		$dompdf->render();
//
//		return $dompdf;
//	}
//
//	public function getDashboardData() {
//		// get event ID
//		$event_ids = \REDCap::getEventNames();
//		$event_id_0 = array_search('Coordinating Center GNG', $event_ids);
//		$event_id_1 = array_search('Event 1', $event_ids);
//		$generate_request_form_complete_field = $this->send_to_sites_instrument . "_complete";
//		$fields = [
//			"institution",
//			"institution_ctsa_name",
//			"institution_non_ctsa_name",
//			"affiliate_ctsa_institution",
//			"budget_request_date",
//			"consideration",
//			"final_gonogo",
//			"final_gonogo_comments",
//			"short_name",
//			"send_to_sites",
//			"request_date",
//			"response_date",
//			$generate_request_form_complete_field
//		];
//
//		for ($i = 1; $i <= 100; $i++) {
//			$fields[] = "institution$i";
//		}
//
//		$params = [
//			"project_id" => $this->getProjectId(),
//			"return_format" => "array",
//			"fields" => $fields,
//			"exportAsLabels" => true
//		];
//		$records = \REDCap::getData($params);
//		if (!$records) {
//			return "REDCap couldn't get institution data at this time.";
//		}
//
//		// get tables
//		$data = [];
//
//		foreach ($records as $record_id => $record) {
//			$site_array = $record['repeat_instances'][$event_id_1][''];
//			$table_rows = [];
//			foreach($site_array as $site_i => $site) {
//				$row = [];
//
//				// determine site name
//				if ($site['institution'] == 500) {
//					$row['name'] = $site['affiliate_ctsa_institution'] . " Affiliate: " . $site['institution_ctsa_name'];
//				} elseif ($site['institution'] == 999) {
//					$row['name'] = "Non-CTSA Site: " . $site['institution_non_ctsa_name'];
//				} else {
//					// $row['name'] = "N/A";
//					$row['name'] = $record[$event_id_0]["institution$site_i"];
//				}
//
//				// $row['date_of_request'] = $site['budget_request_date'];
//				$row['date_of_request'] = $record[$event_id_0]['request_date'];
//
//				if ($site['consideration'] == '0') {
//					$row['date_of_response'] = 'Talk to Clint';
//				} elseif ($site['consideration'] == '1') {
//					$row['date_of_response'] = 'Talk to Clint or use Go/No-Go pending field';
//				} else {
//					// $row['date_of_response'] = "N/A";
//					$row['date_of_response'] = $site["response_date"];
//				}
//
//
//				$row['decision'] = 'N/A';
//				if ($site['final_gonogo'] == '1') {
//					$row['decision'] = 'Go';
//				} elseif ($site['final_gonogo'] == '2') {
//					$row['decision'] = 'No-Go';
//				} elseif ($site['final_gonogo'] == '3') {
//					$row['decision'] = 'Need More Info';
//				}
//				$row['decision_comments'] = $site['final_gonogo_comments'];
//
//				$table_rows[] = $row;
//			}
//
//			$pending_text = "";
//			if ($record[$event_id_0]['send_to_sites'] !== '1' || $record[$event_id_0][$generate_request_form_complete_field] !== '2') {
//				$pending_text = " (PENDING)";
//			}
//
//			$data[$record_id] = [
//				"name" => $record[$event_id_0]['short_name'],
//				"pending" => $pending_text,
//				"table" => $table_rows,
//			];
//		}
//
//		return $data;
//	}
	
	public function getCCSummaryHTML($cc_data) {
        
		
		// if (empty($cc_data)) {
			// throw new \Exception("Tried to output CC Summary Review page, but argument \$cc_data is empty.");
		// }
		global $record;
		// showStaticScheduleArms only needs each visit's totals (visits are 1-based)
		$budget_data = ['arms' => []];
		foreach ($this->getSoeArms($record) as $arm) {
			$visits = [null];
			foreach ($arm['totals'] as $totals) {
				$visits[] = ['summary_totals' => array_combine(self::SOE_TOTAL_KEYS, $totals)];
			}
			$budget_data['arms'][] = ['visits' => $visits];
		}
        $budget_data['idc_rate'] = $cc_data['idc_rate'];
		
		// the study intake form that gets attached to email should not have hyperlinks in first column
		$study_intake_form_no_links = $this->makeStudyIntakeFormForAttachment($cc_data);
		$this->saveIntakeForm($record, $study_intake_form_no_links);
		
		// this version of the study intake table should have hyperlinks in the first column
		$study_intake_form = $this->makeStudyIntakeForm($cc_data);
        $event_id = $this->getFirstEventId();
		$fixed_costs_survey_link = \REDCap::getSurveyLink($record, "administrative_fees", $event_id);
		$personnel_costs_survey_link = \REDCap::getSurveyLink($record, "personnel_costs", $event_id);
		$procedures_survey_link = \REDCap::getSurveyLink($record, "procedures", $event_id);
		$arms_and_visits_survey_link = \REDCap::getSurveyLink($record, "schedule_of_events", $event_id);
		
		?>
		<div id="cc_summary">
		<h3>BUDGET FEASIBILITY SUMMARY PAGE FOR COORDINATING CENTER</h3>
		
		<?php echo $study_intake_form; ?>
		
		<!--FIXED COSTS SUMMARY REVIEW-->
		<div class='pba'>
		<h5 class="table_title"><u><a href='<?=$fixed_costs_survey_link?>'>ADMINISTRATIVE FEES REVIEW</a></u></h5>
		<table class="cc_rev_table blue_table_headers">
			<thead>
				<tr>
					<th>FEE</th>
					<th>$</th>
				</tr>
			</thead>
			<tbody>
			<?php
            $fixedCostTotal = 0;
            foreach ($cc_data['fixed_costs'] as $i => $fixedCost) {
                $fixedCostTotal+= (float)$fixedCost['detail'];
                $formattedFee = self::round2Dec($fixedCost['detail']);
                echo "<tr><td>" . $fixedCost['label'] . "</td>
                        <td class='currency'>" . $formattedFee . "</td></tr>";
            }
            $fixedCostTotal = self::round2Dec($fixedCostTotal);
			?>
            <tr>
                <td>Total</td>
                <td class='currency'><?=$fixedCostTotal?></td>
            </tr>
			</tbody>
		</table>
		</div>

            <?php /*
        <div class='pba'>
            <h5 class="table_title"><u><a href='<?=$personnel_costs_survey_link?>'>PERSONNEL COSTS</a></u></h5>
            <table class="cc_rev_table blue_table_headers">
                <thead>
                <tr>
                    <th>STUDY PERSONNEL</th>
                    <th>COST ($)</th>
                </tr>
                </thead>
                <tbody>
                <?php
                foreach ($cc_data['personnel_costs'] as $i => $personnelCost) {
                    echo "<tr><td>" . $personnelCost['label'] . "</td>
                        <td class='currency'>" . self::round2Dec($personnelCost['detail']) . "</td></tr>";
                }
                ?>
                </tbody>
            </table>
        </div>

		
		<!--PROCEDURE COSTS SUMMARY REVIEW-->
		<div class='pbb pba'>
            <h5 class="table_title"><u><a href='<?=$procedures_survey_link?>'>PROCEDURE COSTS SUMMARY REVIEW</a></u></h5>
		<table class="cc_rev_table green_table_headers">
			<thead>
				<tr>
					<th>Procedure Name</th>
					<th>Reimbursement Amount ($)</th>
				</tr>
			</thead>
			<tbody>
			<?php
			foreach($budget_data['procedures'] as $i => $info) {
				if ($info['routine_care'] === true) {
					$info['cost'] = "Routine Care";
				}
				echo "<tr><td>" . $info['name'] . "</td><td class='currency'>" . self::round2Dec($info['cost']) . "</td></tr>";
			}
			?>
			</tbody>
		</table>
		</div>
		*/?>

		<!--SCHEDULE OF EVENTS REVIEW-->
		<div class='pbb pba'>
		<h5 class="table_title"><u>SCHEDULE OF EVENTS REVIEW</u></h5>

		<?php $armTotals = $this->showStaticScheduleArms($budget_data, $arms_and_visits_survey_link); ?>
		</div>

		<!--FINAL EVALUATION-->
		<div class='pba'>
		<h5 class="table_title"><u>FINAL EVALUATION</u></h5>
		<table class="cc_rev_table blue_table_headers">
			<thead>
				<tr>
					<th>DESCRIPTION</th>
					<th>$</th>
				</tr>
			</thead>
			<tbody>
			<?php
            $totalProjectCost = (float)$fixedCostTotal;
            foreach ($armTotals as $armNum => $armTotal) {
                $accrualGoal = (float)($cc_data["arm_{$armNum}_accrual_goal"] ?? 0);
                $accrualLabel = $accrualGoal;
                if ($accrualGoal <= 0) {
                    //No accrual goal entered for this arm, so count its cost once rather than zeroing it out
                    $accrualGoal = 1;
                    $accrualLabel = 'none, counted as 1';
                }
                $totalProjectCost+= $armTotal['idc_total'] * $accrualGoal;
                echo "<tr><td>Per patient cost per arm $armNum<br/>(arm $armNum effort + procedural cost for all visits)<br/>Accrual goal: $accrualLabel</td>
                        <td class='currency'>" . self::round2Dec($armTotal['idc_total']) . "</td></tr>";
            }
			?>
			<tr>
				<td>Administration Fee</td>
				<td class='currency'><?=$fixedCostTotal?></td>
			</tr>
			<tr>
				<td>Total Project Cost</td>
				<td class='currency'><?=self::round2Dec($totalProjectCost)?></td>
			</tr>
			</tbody>
		</table>
		</div>
		
		</div>
		<script type="text/javascript">
			$().ready(function() {
				$('head').append('<link rel="stylesheet" href="<?= $this->getUrl("css/cc_summary.css"); ?>">');
			});
		</script>
		<?php
	}
	
	public function replaceScheduleFields($record) {
		$_GET['rid'] = $record;
  
		// retrieve name of configured budget table field
		$schedule_field = $this->getProjectSetting('budget_table_field');

		// the form is already rendered when this hook runs, so swap the field for a loading
		// message right away instead of waiting for the table to build on document ready
		?>
		<script type="text/javascript">
			$('#<?= $schedule_field; ?>-tr')
				.before("<div id='budgetTable'><img src='<?= $this->getUrl('icons/progress_circle.gif'); ?>' alt=''> Loading Schedule of Events...</div>")
				.hide();
		</script>
		<?php

		// start buffering to catch getBudgetTable output (html)
		ob_start();
        // TODO refactor when converting to twig
        //$procedures, $arms, and $efforts are defined in this include.
		include('php/getBudgetTable.php');
		// escape quotation marks
		$budget_table = addslashes(ob_get_contents());
		ob_end_clean();
		// remove newlines and tabs
		$budget_table = str_replace(array("\n", "\r", "\t"), '', $budget_table);
		// we didn't use json_encode above because getBudgetTable.php outputs HTML, not JSON
		
		// saved counts, one entry per arm
		$soe_arms = $this->getSoeArms($record);
        $idcRate = $this->getIdcRate($record);

		?>
		<script type="text/javascript">
			Budget = {
				budget_css_url: '<?= $this->getUrl('css/budget.css'); ?>',
				procedures_json: '<?= json_encode($procedures, JSON_HEX_APOS|JSON_HEX_QUOT) ?>',
				efforts_json: '<?= json_encode($efforts, JSON_HEX_APOS|JSON_HEX_QUOT) ?>',
                idc_rate: '<?= $idcRate ?? 0 ?>'
			}
			
			BudgetSurvey = {
				schedule_field: "<?= $schedule_field; ?>",
				budget_table: "<?=$budget_table;?>",
				soe_arms: <?= json_encode($soe_arms, JSON_HEX_TAG|JSON_HEX_AMP); ?>,
				markChanged: function() {
					// changes aren't written to a field until submit, so flag them
					// for REDCap's own "leave page?" prompt. Its save buttons turn that prompt off
					if (Budget.initialized && typeof setDataEntryFormValuesChanged === 'function') {
						setDataEntryFormValuesChanged(BudgetSurvey.schedule_field);
					}
				}
			}
			
			$(document).ready(function() {
				if (Budget.procedures_json.length > 0) {
					Budget.procedures = JSON.parse(Budget.procedures_json);
				}
                if (Budget.efforts_json.length > 0) {
                    Budget.efforts = JSON.parse(Budget.efforts_json);
                }
				// if (BudgetSurvey.soe_json.length > 0) {
				// 	BudgetSurvey.soe_data = JSON.parse(BudgetSurvey.soe_json);
				// }
				// replaces the loading message added above
				$('#budgetTable').html(BudgetSurvey.budget_table);
			});
		</script>
		<script type='text/javascript' src='<?= $this->getUrl('js/budget.js'); ?>'></script>
		<?php
	}
	
	public function replaceGoNoGoFields($record, $instance) {
		// get budget table data
		$budget_table = $this->getBudgetTableData($record);
		
		// get Go/No-Go table data and field name
		$gonogo_table_data = json_encode($this->getGoNoGoTableData($record, $instance));
		$gonogo_table_field = $this->getProjectSetting('gonogo_table_field');
		$save_arm_fields_url = $this->getUrl('php/saveArmFields.php', true);
		?>
		<script type="text/javascript">
			TINGoNoGo = {
				record_id: '<?= $record; ?>',
				instance: '<?= $instance; ?>',
				gng_field: '<?= $gonogo_table_field; ?>',
				schedule: <?= $budget_table; ?>,
				gng_data: <?= $gonogo_table_data; ?>,
				css_url: "<?= $this->getUrl('css/gonogo.css'); ?>",
				save_arm_fields_url: '<?= $save_arm_fields_url; ?>'
			}
		</script>
		<script type='text/javascript' src='<?= $this->getUrl('js/gonogo.js'); ?>'></script>
		<?php
	}
	
	public function replaceSummaryReviewField($record) {
		// get budget table data
		$budget_table = $this->getBudgetTableData($record);
        //If there's no data then create an empty JS object so it doesn't error out and display nothing.
        if (empty($budget_table)){
            $budget_table = json_encode([]);
        }
		
		$summary_review_field = $this->getProjectSetting('summary_review_field');
		
		$summary_review_data = $this->getSummaryReviewData($record);
		$summary_review_data = json_encode($summary_review_data, JSON_HEX_APOS);
//		$gonogo_table_field = json_encode($this->getProjectSetting('gonogo_table_field'));
//		$save_arm_fields_url = $this->getUrl('php/saveArmFields.php');
		?>
		<script type="text/javascript">
			BudgetSummary = {
				record_id: '<?= $record; ?>',
				summary_review_field: '<?= $summary_review_field; ?>',
				summary_data:<?= $summary_review_data; ?>,
				schedule: <?= $budget_table; ?>,
				css_url: "<?= $this->getUrl('css/summary.css'); ?>"
			}
		</script>
		<script type='text/javascript' src='<?= $this->getUrl('js/summary.js'); ?>'></script>
		<?php
	}
	
	public function replaceCCSummaryReviewField($record, $instance, $event_id) {
		$cc_html_url = $this->getUrl("cc_summary.php");
		$soe_csv_url = $this->getUrl("php/downloadScheduleOfEvents.php") . "&record=$record";
		// csv has nothing to download until the SoE is saved
		$soe_csv_disabled = empty($this->getSoeArms($record)) ? 'disabled' : '';
		$cc_replace_field = "summary_review_upload";
		?>
		<script type="text/javascript">
			BudgetSummary = {
				record_id: '<?= $record; ?>',
				event_id: '<?= $event_id; ?>',
				instance: '<?= $instance; ?>',
				cc_summary_review_field: '<?= $cc_replace_field; ?>',
				cc_html_url: '<?= $cc_html_url; ?>'
			}
			$(document).ready(function() {
				if (typeof BudgetSummary.cc_summary_review_field == 'string') {
					$('#' + BudgetSummary.cc_summary_review_field + '-tr').hide();
					$('#surveyinstructions').after("<div id='cc_summary_review'></div>");
					// $("#cc_summary_review_td").append("<div id='cc_summary_review'></div>");
					var ajax_url = BudgetSummary.cc_html_url + "&record_id=" + encodeURI(BudgetSummary.record_id) + "&event_id=" + encodeURI(BudgetSummary.event_id);
					$.ajax(ajax_url).done(function(data) {
						var div = $("div#cc_summary_review");
						div.html(data);
					});
				}
				// csv and print buttons go with the survey buttons at the end of the page
				$("tr.surveysubmit tbody").append("<tr><td colspan='2' style='text-align:center;padding:1px 0px 6px 0px;'><button type='button' class='jqbutton nowrap ui-button ui-corner-all ui-widget soe_csv' <?= $soe_csv_disabled; ?> onclick='window.location.href=\"<?= $soe_csv_url; ?>\";return false;'>Schedule of Events CSV</button></td></tr>");
				$("tr.surveysubmit tbody").append("<tr><td colspan='2' style='text-align:center;padding:1px 0px 6px 0px;'><button type='button' class='jqbutton nowrap ui-button ui-corner-all ui-widget print_summary' onclick='window.print();return false;'>Print PDF</button></td></tr>");
				$("button.soe_csv, button.print_summary").button();
			});
		</script>
		<?php
	}
	
	private function changeSurveySubmitButton($record_id, $event_id, $current_survey_name) {
        $form_sequence = $this->getFormsForEventId($event_id);
		$current_survey_index = array_search($current_survey_name, $form_sequence);
		$next_survey_name = $form_sequence[$current_survey_index + 1];
		
		if ($current_survey_name == end($form_sequence)) {
			?>
			<style>
				button[name="submit-btn-saverecord"].tin-generate-requests {
					max-width: 250px !important;
				}
			</style>
			<script type="text/javascript">
				$(document).ready(function() {
					// remove existing onclick attribute
					var submit_button = $("button[name='submit-btn-saverecord']");
					submit_button.attr('onclick', 'return false;');
					submit_button.button();
					
					// forward user to dashboard page upon survey completion
					submit_button.text("Generate & Send Budget Request");
					submit_button.addClass("tin-generate-requests");
					
					// register click event
					$('body').on("click", "button[name='submit-btn-saverecord']", function(event) {
						// edit form action so redcap_survey_complete can know to do it's thing (redirect the user to summary review page)
						var form_action = $('#form').attr('action');
						
						// add end survey param to prevent survey queue and autocomplete from preventing user from getting redirected
						form_action = $('#form').attr('action');
						var end_survey_param = "&__endsurvey=1";
						if (!form_action.includes(end_survey_param)) {
							$('#form').attr('action', form_action + end_survey_param);
						}
						
						// update form action
						form_action = $('#form').attr('action');
						
						// submit form
						$(this).button('disable');
						dataEntrySubmit(this);
						return false;
					});
				});
			</script>
			<?php
			return;
		}
		?>
		<script type="text/javascript">
			$(document).ready(function() {
				var submit_button = $("button[name='submit-btn-saverecord']");
				submit_button.html("Next");
				submit_button.attr('onclick', '');
				
				// register new click event for old submit button (now with "Next" label)
				$('body').on("click", "button[name='submit-btn-saverecord']", function(event) {
					// edit form action so redcap_survey_complete can know to do it's thing (redirect the user to summary review page)
					var form_action = $('#form').attr('action');
					var redirect_parameter = "&__gotosurvey=<?=$next_survey_name?>";
					if (!form_action.includes(redirect_parameter)) {
						$('#form').attr('action', form_action + redirect_parameter);
					}
					
					// submit form
					$(this).button('disable');
					dataEntrySubmit(this);
					return false;
				});
			});
		</script>
		<?php
	}
	
	private function addDownloadProcedureResourceButton($record, $event_id, $repeat_instance) {
		$dl_proc_wb_url = $this->getUrl("php/downloadProceduresWorkbook.php", true) . "&record=$record&event_id=$event_id&instance=$repeat_instance";
		?>
		<script type="text/javascript">
			$(document).ready(function() {
				var link = "<a href='<?= $dl_proc_wb_url ?>'>Download Study Procedure List <i class='fas fa-download'></i></a>";
				$("#future_procedure_file-tr span").replaceWith(link)
			});
		</script>
		<?php
	}
	
	private function getRecordFormStatus($record_id, $instrument, $event_id) {
		$form_name = $instrument . "_complete";
		$params = [
			"project_id" => $this->getProjectId(),
			"return_format" => 'json',
			"records" => $record_id,
			"fields" => $form_name,
			"events" => $event_id
		];
		$data = json_decode(\REDCap::getData($params), true);
		return $data[0][$form_name];
	}
	
	private function addSummaryReviewLinkToSurvey($rid, $inst, $eid) {
		$buttonHtml = <<<HEREDOC
	<tr>\
		<td colspan=\"2\" style=\"text-align:center;padding:1px 0px 6px 0px;\">\
			<button tabindex=\"1\" name=\"submit-btn-gotosummary\" class=\"jqbutton nowrap ui-button ui-corner-all ui-widget saveandgotosummary\">Save &amp; Go to Review Summary Page</button>\
		</td>\
	</tr>
HEREDOC;
		?>
		<script type="text/javascript">
			$(document).ready(function() {
				// get button html from server
				var buttonHtml = "<?php echo($buttonHtml); ?>";
				
				// add button to survey and initialize with .button()
				$("tr.surveysubmit tbody").append(buttonHtml);
				var button = $("button.saveandgotosummary");
				button.button();
				
				// register click event
				$('body').on("click", "button.saveandgotosummary", function(event) {
					// edit form action so redcap_survey_complete can know to do it's thing (redirect the user to summary review page)
					var form_action = $('#form').attr('action');
					var redirect_parameter = "&__gotosummaryreview=1";
					if (!form_action.includes(redirect_parameter)) {
						$('#form').attr('action', form_action + redirect_parameter);
					}
					
					// submit form
					$(this).button('disable');
					dataEntrySubmit(this);
					return false;
				});
			});
		</script>
		<?php
	}
	
	private function convertSaveAndReturnLaterButton() {
		?>
		<script type="text/javascript">
			$(document).ready(function() {
				// remove existing onclick attribute
				var saveAndReturnButton = $("button[name='submit-btn-savereturnlater']");
				saveAndReturnButton.attr('onclick', 'return false;');
				saveAndReturnButton.button();
				
				// register click event
				$('body').on("click", "button[name='submit-btn-savereturnlater']", function(event) {
					// edit form action so redcap_survey_complete can know to do it's thing (redirect the user to summary review page)
					var form_action = $('#form').attr('action');
					
					// add end survey param to prevent survey queue and autocomplete from preventing user from getting redirected
					form_action = $('#form').attr('action');
					var end_survey_param = "&__endsurvey=1";
					if (!form_action.includes(end_survey_param)) {
						$('#form').attr('action', form_action + end_survey_param);
					}
					
					// update form action
					form_action = $('#form').attr('action');
					
					// submit form
					$(this).button('disable');
					dataEntrySubmit(this);
					return false;
				});
			});
		</script>
		<?php
	}
	
	//public function downloadProceduresWorkbook($record_id, $event_id, $instance) {
	//	$budget_field = $this->getProjectSetting('budget_table_field');
	//	if (empty($budget_field)) {
	//		return;
	//	}
	//
	//	$study_short_name_field = "short_name";
	//	try {
	//		$params = [
	//			"project_id" => $this->getProjectId(),
	//			"return_format" => "array",
	//			"records" => $record_id,
	//			"fields" => [$budget_field, $study_short_name_field]
	//		];
	//		$data = \REDCap::getData($params);
	//		$budget_data = json_decode($data[$record_id][$this->getFirstEventId()][$budget_field], true);
	//		$procedures = $budget_data['procedures'];
	//	} catch (\Exception $e) {
	//		return;
	//	}
	//
	//	if (empty($procedures)) {
	//		return;
	//	}
	//
	//	// create workbook from template in module directory
	//	$module_path = $this->getModulePath();
	//	require "$module_path" . "vendor/autoload.php";
	//	$reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader("Xlsx");
	//	$workbook = $reader->load($module_path . "templates/procedures.xlsx");
	//	$sheet = $workbook->getActiveSheet();
	//
	//	// update study name in wb first cell
	//	$study_name = $data[$record_id][$this->getFirstEventId()][$study_short_name_field] ?? "<study name>";
	//	$sheet->setCellValue("A1", "All Procedures for $study_name");
	//	// update workbook cells
	//	for ($i = 0; $i < 100; $i++) {
	//		$name = $procedures[$i-1]['name'];
	//		$cpt = $procedures[$i-1]['cpt'];
	//
	//		$sheet->setCellValue("B" . ($i + 3), $name);
	//		$sheet->setCellValue("C" . ($i + 3), $cpt);
	//	}
	//
	//	// download workbook to user
	//	header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
	//	header('Content-Disposition: attachment;filename="Procedures.xlsx"');
	//	header('Cache-Control: max-age=0');
	//	$writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($workbook, 'Xlsx');
	//	$writer->save('php://output');
	//}
	
	public function getSiteInstances($record_id) {
		// build list of form _complete field names for forms in event 2
		$fields = [];
		
		// add record ID field (to get extra identifying fields like redcap_repeat_instance from getData
		$fields[] = $this->getRecordIdField();
		// get this field too
		$fields[] = 'institution';
		
		// build parameters array and get data
		$parameters = [
			"project_id" => $this->getProjectId(),
			"return_format" => 'json',
			"records" => $record_id,
			"fields" => $fields
		];
		$data = json_decode(\REDCap::getData($parameters), true);
		
		// remove non event 2 instance objects
		foreach($data as $index => $obj) {
			if (empty($obj['redcap_repeat_instance']))
				unset($data[$index]);
		}
		
		// re-index
		$data = array_values($data);
		
		return $data;
	}
	
	public function getInstitutionNames($record_id) {
		$names = [];
		
		// build parameters array and get data
		$fields = [];
		for ($i = 1; $i <= 50; $i++) {
			$fields[] = "institution$i";
		}
		$parameters = [
			"project_id" => $this->getProjectId(),
			"return_format" => 'json',
			"records" => $record_id,
			"fields" => $fields
		];
		$data = json_decode(\REDCap::getData($parameters), true)[0];
		
		foreach ($fields as $i => $name) {
			$names[$i+1] = $data[$name];
		}
		return $names;
	}
	
	public function determineRecordIdFromMessage($email_message) {
		// $pattern = "/You have been identified as a possible site for (.*?)\./";
		$pattern = "/with their proposal titled: (.*?)\./";
		preg_match($pattern, $email_message, $match);
		$short_name = $match[1];
		if (empty($short_name)) {
			// todo: how to handle failure?
			return;
		}
		$rid_field = $this->getRecordIdField();
		$eid1 = $this->getFirstEventId();
		$parameters = [
			"project_id" => $this->getProjectId(),
			"return_format" => 'json',
			"events" => $eid1,
			"filterLogic" => "[short_name]='$short_name'",
			"fields" => $rid_field
		];
		try {
			$data = json_decode(\REDCap::getData($parameters), true);
			$rid = $data[0][$rid_field];
			if (empty($rid)) {
				throw new \Exception("Couldn't determine record ID from the given email message");
			}
		} catch (\Exception $e) {
			return null;
		}
		return $rid;
	}
	
	public function saveIntakeForm($record, $intake_form) {
		if (empty($record)) {
			// todo, how to handle failure?
			return;
		}
		$this->removeLogs("record = ? AND message = ?", [
			$record,
			'study_intake_form_message'
		]);
		$this->log("study_intake_form_message", [
			"record" => $record,
			"study_intake_form" => $intake_form
		]);
	}
	
	public function getStudyIntakeForm($record) {
		$sql = "SELECT study_intake_form WHERE record = ? AND message = ?";
		$result = $this->queryLogs($sql, [
			$record,
			"study_intake_form_message"
		]);
		return $result->fetch_assoc()['study_intake_form'];
	}
	
	public function makeStudyIntakeForm($cc_data) {
		$td1 = $cc_data['cc_contact_person_fn'] . ' ' . $cc_data['cc_contact_person_ln'] . '<br/>' . $cc_data['cc_email'] . '<br/>' . $cc_data['cc_phone_number'];
		$funding_mechanism = $cc_data['funding_mechanism'] ?? $cc_data['funding_other'];
		
		$survey_link = \REDCap::getSurveyLink($cc_data[$this->getRecordIdField()], $this->study_intake_form_name, $this->getFirstEventId());
		
		if (!empty($cc_data['protocol_synopsis'])) {
			$project_id = $this->getProjectId();
			$page = $this->study_intake_form_name;
			$edoc_id = $cc_data['protocol_synopsis'];
			$edoc_id_hash = \Files::docIdHash($edoc_id);
			$protocol_link = APP_PATH_WEBROOT . "DataEntry/file_download.php?pid=$project_id&field_name=protocol_synopsis&record={$cc_data[$this->getRecordIdField()]}&event_id={$this->getFirstEventId()}&doc_id_hash=$edoc_id_hash&instance=1&id=$edoc_id";
			$protocol_link = "<a href='$protocol_link'>Protocol Synopsis File</a>";
		} else {
			$protocol_link = "<small style='font-weight: bold; color: #777;'>(No protocol synopsis file attached)</small>";
		}
		
		$styles = [];
		$styles['title'] = "style=\"font-weight: 200; font-size: 1.5rem; align-self: start; margin-left: 12%; margin-top: 24px;\"";
		$styles['table'] = "style=\"border: 1px solid black; font-size: 1rem; padding: 8px; text-align: center;\"";
		$styles['th'] = "style=\"border: 1px solid black; font-size: 1rem; color: white; padding: 6px 18px 24px 18px; text-align: left;\"";
		$styles['td'] = "style=\"border: 1px solid black; font-size: 1rem; padding: 8px; text-align: left;\"";
		
		return <<<HEREDOC
		<!--STUDY INTAKE FORM-->
		<div>
		<h5 class="table_title" {$styles['title']}><u><a href="$survey_link" >TRIAL BUDGET INFORMATION</a></u></h5>
		<table class="cc_rev_table blue_table_headers" {$styles['table']}>
			<thead>
				<tr>
					<th {$styles['th']}>COORDINATING CENTER/STUDY INFORMATION</th>
					<th {$styles['th']}>INFORMATION PROVIDED</th>
				</tr>
			</thead>
			<tbody>
				<tr>
					<td {$styles['td']}>Coordinating Center Contact Information</td>
					<td {$styles['td']}>$td1</td>
				</tr>
				<tr>
					<td {$styles['td']}>Short Study Name</td>
					<td {$styles['td']}>{$cc_data['short_name']}</td>
				</tr>
				<tr>
					<td {$styles['td']}>Protocol Synopsis</td>
					<td {$styles['td']}>$protocol_link</td>
				</tr>
				<tr>
					<td {$styles['td']}>Sponsor/Funding Source</td>
					<td {$styles['td']}>{$cc_data['cc_name']}</td>
				</tr>
				<tr>
					<td {$styles['td']}>Accrual Goal</td>
					<td {$styles['td']}>{$cc_data['accrual_goal']}</td>
				</tr>
				<tr>
					<td {$styles['td']}>IDC %</td>
					<td {$styles['td']}>{$cc_data['idc_rate']}</td>
				</tr>
				<tr>
					<td {$styles['td']}>IRB Number</td>
					<td {$styles['td']}>{$cc_data['irb_number']}</td>
				</tr>
				<tr>
					<td {$styles['td']}>eSMART Number</td>
					<td {$styles['td']}>{$cc_data['esmart_number']}</td>
				</tr>
			</tbody>
		</table>
		</div>
HEREDOC;
	}
	
	public function makeStudyIntakeFormForAttachment($cc_data) {
		// this function should be exactly as above, except the first column should contain no hyperlinks
		
		$td1 = $cc_data['cc_contact_person_fn'] . ' ' . $cc_data['cc_contact_person_ln'] . '; ' . $cc_data['cc_email'] . '; ' . $cc_data['cc_phone_number'];
		$funding_mechanism = $cc_data['funding_mechanism'] ?? $cc_data['funding_other'];
		
		$survey_link = \REDCap::getSurveyLink($cc_data['record_id'], $this->study_intake_form_name, $cc_data['event_id']);
		
		if (!empty($cc_data['protocol_synopsis'])) {
			$project_id = $this->getProjectId();
			$page = $this->study_intake_form_name;
			$edoc_id = $cc_data['protocol_synopsis'];
			$edoc_id_hash = \Files::docIdHash($edoc_id);
			$protocol_link = APP_PATH_WEBROOT . "DataEntry/file_download.php?pid=$project_id&field_name=protocol_synopsis&record={$cc_data[$this->getRecordIdField()]}&event_id={$this->getFirstEventId()}&doc_id_hash=$edoc_id_hash&instance=1&id=$edoc_id";
			$protocol_link = "<a href='$protocol_link'>Protocol Synopsis File</a>";
		} else {
			$protocol_link = "<small style='font-weight: bold; color: #777;'>(No protocol synopsis file attached)</small>";
		}
		
		$styles = [];
		$styles['title'] = "style=\"font-weight: 200; font-size: 1.5rem; align-self: start; margin-left: 12%; margin-top: 24px;\"";
		$styles['table'] = "style=\"border: 1px solid black; font-size: 1rem; padding: 8px; text-align: center;\"";
		$styles['th'] = "style=\"border: 1px solid black; font-size: 1rem; color: white; padding: 6px 18px 24px 18px; text-align: center;\"";
		$styles['td'] = "style=\"border: 1px solid black; font-size: 1rem; padding: 8px; text-align: center;\"";
		
		return <<<HEREDOC
		<!--STUDY INTAKE FORM-->
		<div>
		<h5 class="table_title" {$styles['title']}><u>STUDY INTAKE FORM</u></h5>
		<table class="cc_rev_table blue_table_headers" {$styles['table']}>
			<thead>
				<tr>
					<th {$styles['th']}>COORDINATING CENTER/STUDY INFORMATION</th>
					<th {$styles['th']}>INFORMATION PROVIDED</th>
				</tr>
			</thead>
			<tbody>
				<tr>
					<td>Coordinating Center Contact Information</td>
					<td {$styles['td']}>$td1</td>
				</tr>
				<tr>
					<td>Short Study Name</td>
					<td {$styles['td']}>{$cc_data['short_name']}</td>
				</tr>
				<tr>
					<td>Protocol Synopsis</td>
					<td {$styles['td']}>$protocol_link</td>
				</tr>
				<tr>
					<td>Brief Study Description</td>
					<td {$styles['td']}>{$cc_data['brief_stud_description']}</td>
				</tr>
				<tr>
					<td>Description of Study Intervention</td>
					<td {$styles['td']}>{$cc_data['prop_summary_describe2_5f5']}</td>
				</tr>
				<tr>
					<td>Enrollment Goals</td>
					<td {$styles['td']}>
						Estimated number of subjects: {$cc_data['number_subjects']}<br>
						Study Population: {$cc_data['study_population']}<br>
						Estimated number of sites: {$cc_data['number_sites']}
					</td>
				</tr>
				<tr>
					<td>Funding/Support for the Proposal</td>
					<td {$styles['td']}>Current funding source: {$cc_data['funding_source']}<br>
						Funding mechanism: $funding_mechanism<br>
						Identified I/C: {$cc_data['institute_center']}<br>
						Grant/application number: {$cc_data['grant_app_no']}<br>
						FOA (if applicable): {$cc_data['funding_opp_announcement']}<br>
						Anticipated total budget (direct and indirect): {$cc_data['anticipated_budget']}<br>
						Total duration of funding period: {$cc_data['funding_duration']}
					</td>
				</tr>
			</tbody>
		</table>
		</div>
HEREDOC;
	}


    public function getPriceCheckerApi() {
        if (!$this->priceCheckerApi) {
            $this->priceCheckerApi = new PriceCheckerAPI(
                    $this->getProjectSetting('pricechecker_endpoint_url'),
                    $this->getProjectSetting('pricechecker_user'),
                    $this->getProjectSetting('pricechecker_pass'));
        }

        return $this->priceCheckerApi;
    }

	public function redcap_every_page_top($project_id) {
        $this->initialize();
        $event_id = $_GET['event_id'];
        $instrument = $_GET['page'];
        $request_uri = $_SERVER['REQUEST_URI'];
        if ($instrument == $this->study_intake_form_name && $_GET['__endpublicsurvey']) {
            $record   = $_GET['id'];
            $event_id = $_GET['event_id'];
            if (strpos($request_uri, '__gotosurvey=') !== false) {
                preg_match("/__gotosurvey=(.*?)(?:&|$)/", $request_uri, $matches);
                $next_survey_name = $matches[1];
                $surveyLink       = \REDCap::getSurveyLink($record, $next_survey_name, $event_id);
                // this works but survey queue and survey auto-continue features will rewrite location headers if configured to do so via the form's 'Survey Settings' page
                header("Location: $surveyLink");
            }
        }
    }
	
	public function redcap_survey_page($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
        $this->initialize();
		// replace schedule of event field in survey page with generated table
		if ($instrument == $this->getBudgetForm()) {
			$this->replaceScheduleFields($record);
		}
        
        if ($instrument == $this->getProceduresForm()) {
            ?>
                <style>
                    .ui-autocomplete-loading {
                        background: white url("<?= $this->getUrl("icons/progress_circle.gif"); ?>") right center no-repeat;
                    }
                </style>
                <script type="application/javascript"> let ajax_url = '<?= $this->getUrl('ajax.php'); ?>';</script>
                <script type='text/javascript' src='<?= $this->getUrl('js/priceChecker.js'); ?>'></script>
            <?php
            // saving updates the Schedule of Events (see redcap_save_record), so warn before counts are dropped
            $counted_procedures = $this->getSoeCountedProcedures($record);
            if (!empty($counted_procedures)) {
                ?>
                <script type="text/javascript">
                    $(document).ready(function() {
                        var counted = <?= json_encode($counted_procedures, JSON_HEX_TAG|JSON_HEX_AMP); ?>;
                        // saved values can hold html entities, the inputs show them decoded
                        var decode = function(text) {
                            return $('<textarea></textarea>').html(text).text();
                        };
                        // REDCap calls this once its own checks pass, right before submitting
                        var submitForm = window.formSubmitDataEntry;
                        window.formSubmitDataEntry = function() {
                            var args = arguments;
                            var names = [];
                            var proc_count = Number($('[name="proc"]').val());
                            for (var i = 1; i <= proc_count; i++) {
                                names.push($('[name="procedure' + i + '"]').val());
                            }
                            var lost = counted.filter(function(name) {
                                return !names.includes(decode(name));
                            });
                            if (lost.length == 0) {
                                return submitForm.apply(this, args);
                            }
                            var list = $('<ul></ul>');
                            lost.forEach(function(name) {
                                list.append($('<li></li>').text(decode(name)));
                            });
                            simpleDialog("<p>These procedures were renamed or removed. Their counts on the Schedule of Events will be cleared when you save:</p>" + list.prop('outerHTML'),
                                "Schedule of Events counts will be removed", null, 500, null, "Cancel", function() {
                                    submitForm.apply(window, args);
                                }, "Save");
                        };
                    });
                </script>
                <?php
            }
        }
		
		if ($event_id == $this->getFirstEventId()) {
            if ($instrument != $this->getSummaryForm()) {
                $this->addSummaryReviewLinkToSurvey($record, $instrument, $event_id);
            }
            else {
                $this->replaceCCSummaryReviewField($record, $repeat_instance, $event_id);
            }
			//$this->convertSaveAndReturnLaterButton();
			$this->changeSurveySubmitButton($record, $event_id, $instrument);
		}
		
		$site_event_forms_to_convert_submit_button = [
            "budget_review_and_feasibility",
            "review_fixed_costs",
			"enter_cost_to_run_procedure",
			"gonogo_table"
		];
		if (in_array($instrument, $site_event_forms_to_convert_submit_button) !== false) {
			$this->changeSurveySubmitButton($record, $event_id, $instrument);
		}
	}
    
    public function redcap_survey_complete($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
        $this->initialize();
    
        $request_uri = $_SERVER['REQUEST_URI'];
        if (strpos($request_uri, '__gotosurvey=') !== false) {
            preg_match("/__gotosurvey=(.*?)(?:&|$)/", $request_uri, $matches);
            $next_survey_name = $matches[1];
            $surveyLink       = \REDCap::getSurveyLink($record, $next_survey_name, $event_id);
            // this works but survey queue and survey auto-continue features will rewrite location headers if configured to do so via the form's 'Survey Settings' page
            header("Location: $surveyLink");
        }
    
        if (strpos($request_uri, '__gotosummaryreview=1') !== false) {
            $surveyLink = \REDCap::getSurveyLink($record, 'summary_review_page', $event_id);
            header("Location: $surveyLink");
        }
    }

	public function redcap_save_record($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
		$this->initialize();

		if ($instrument == $this->getBudgetForm()) {
			// budget.js posts changed arms as soe-arm-N. REDCap skips post names with a dash when
			// saving fields, and decodes html entities in post values, so do the same here
			if (!isset($_POST['soe-arm-count'])) {
				return;
			}
			$arm_count = (int)$_POST['soe-arm-count'];
			$arms = [];
			for ($arm_num = 1; $arm_num <= $arm_count; $arm_num++) {
				if (!isset($_POST["soe-arm-$arm_num"])) {
					continue;
				}
				$arm = json_decode(html_entity_decode($_POST["soe-arm-$arm_num"], ENT_QUOTES), true);
				if (!is_array($arm)) {
					\REDCap::logEvent($this->moduleName, "Schedule of Events arm $arm_num could not be read, so no arms were saved.", "", $record, $event_id);
					return;
				}
				$arms[$arm_num] = $arm;
			}
			$this->saveSoeArms($record, $arms, $arm_count);
		} elseif (in_array($instrument, [$this->getProceduresForm(), 'personnel_costs', $this->study_intake_form_name])) {
			// procedures, effort rates and the IDC rate all feed the saved SoE
			$this->syncSoeWithInstruments($record);
		}
	}
	
	//public function redcap_email($to, $from, $subject, $message, $cc, $bcc, $fromName, $attachments) {
	//	$magic_text = 'LDVj89w3j4v9SJG43w4gsdkgjg4J';
	//
	//	// return (null) early if we don't find the magic text in the email message
	//	if (strpos($message, $magic_text) === false) {
	//		return;
	//	}
	//	// if email already has study intake form attachment, throw exception because that should never happen
	//	if (isset($attachments["Study_Intake_Form.html"])) {
	//		$err_msg = "redcap_email is called with a message that includes the alert marker text ($magic_text) AND an attached 'Study_Intake_Form.html'. It's likely this email was improperly generated/handled.";
	//		$this->log_email_event($to, $from, $subject, $err_msg);
	//		throw new \Exception("redcap_email is called with a message that includes the alert marker text ($magic_text) AND an attached 'Study_Intake_Form.html'. It's likely this email was improperly generated/handled.");
	//	}
	//
	//	// determine the record this email is associated with (always log failure to determine record ID)
	//	$rid = $this->determineRecordIdFromMessage($message);
	//	if (empty($rid)) {
	//		$log_msg = "The ".$this->moduleName." will not send this email -- can't determine record ID to fetch Study Intake Form!";
	//		$this->log_email_event($to, $from, $subject, $log_msg);
	//		return false;
	//	}
	//
	//
	//	// add Study Intake Form to new email and send (via ::email)
	//	$new_attachments = $attachments;
	//	$intake_form = $this->getStudyIntakeForm($rid);
	//
	//	// add stylesheet, metadata, html element and head/body wrappers and then convert to PDF
	//	$dompdf = $this->packageStudyIntakeFormAndConvertToPDF($intake_form);
	//	$pdf_output_string = $dompdf->output();
	//
	//	$temp_file_name = tempnam(APP_PATH_TEMP, 'INSTITUTEBUDGET_ATTACHMENT');
	//	$temp_file = fopen($temp_file_name, "w");
	//	fwrite($temp_file, $pdf_output_string);
	//	fclose($temp_file);
	//	$new_attachments["Proposal Information.pdf"] = $temp_file_name;
	//
	//	// remove $magic_text from message to prevent infinite loop
	//	$message = str_replace($magic_text, "", $message);
	//	$email_sent = \REDCap::email($to, $from, $subject, $message, $cc, $bcc, $fromName, $new_attachments);
	//
	//	// determine whether we should log successful attachment/resends or not
	//	$log_successful_sends = $this->getProjectSetting('enable_email_logging');
	//	if ($email_sent && $log_successful_sends) {
	//		$log_msg = "The ".$this->moduleName." is capturing this email, attaching a Study Intake Form, and re-sending the email.";
	//		$this->log_email_event($to, $from, $subject, $log_msg);
	//	} else {
	//		$log_msg = "The ".$this->moduleName." attached a Study Intake Form but failed to send this email (\REDCap::email failure)";
	//		$this->log_email_event($to, $from, $subject, $log_msg);
	//	}
	//
	//	// prevent intercepted email from sending (it doesn't have the Study Intake Form attached)
	//	return false;
	//}
    
    public function redcap_module_link_check_display($project_id, $link) {
        if(!empty($project_id)) {
            return $link;
        }
    }
	
	private function log_email_event($to, $from, $subject, $log_message) {
		\REDCap::logEvent($this->moduleName, "Found 'Identify Site' email from Budget project Alert:
		to: " . db_escape($to) . "
		from: " . db_escape($from) . "
		subject: " . db_escape($subject) . "
		action: $log_message");
	}
	
}