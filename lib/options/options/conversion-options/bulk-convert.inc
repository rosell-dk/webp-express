<tr>
    <th scope="row">
        Bulk convert
        <?php
            echo helpIcon(
                'Click the button to open dialog for bulk converting. PS: The bulk conversion is using the last saved settings.</p>'
            );
        ?>
    </th>
    <td>
        <div id="conversionlog" class="das-popup">
            <div id="conversionlog_content">
            </div>
            <button onclick="closeDasPopup()" class="button button-primary" type="button" style="position:absolute; bottom:20px">
                Close
            </button>
        </div>
        <div>
            <button onclick="openBulkConvertPopup()" class="button button-secondary" type="button">Bulk Convert</button>
            <button onclick="openBulkReconvertPopup()" class="button button-secondary" type="button">Bulk Reconvert</button>
            <div id="bulkconvertpopup" class="das-popup">
                <button class="bulk-close" type="button" aria-label="Close" onclick="closeDasPopup()">&times;</button>
                <h2 id="bulkTitle"></h2>
                <div id="bulkconvertcontent">
                    <div id="bulkStartScreen">
                        <div id="bulkShortDescription" class="bulk-description"></div>
                        <div id="bulkFullDescription" class="bulk-description" style="display:none"></div>
                        <p><button id="bulkMoreBtn" class="button-link" type="button">More</button></p>
                        <div id="bulkTypeFilter" style="display:none;margin:10px 0">
                            <label style="margin-right:15px"><input type="checkbox" id="bulkTypeJpeg" checked> JPEG</label>
                            <label><input type="checkbox" id="bulkTypePng" checked> PNG</label>
                        </div>
                        <p id="bulkLastRun" style="display:none"></p>
                        <p>
                            <button id="bulkStartBtn" class="button button-primary" type="button">Start bulk conversion</button>
                            <button id="bulkViewLastBtn" class="button" type="button" style="display:none">View last result</button>
                        </p>
                    </div>
                    <div id="bulkInterruptedScreen" style="display:none">
                        <p id="bulkInterruptedText"></p>
                        <p>
                            <button id="bulkResumeBtn" class="button button-primary" type="button">Resume</button>
                            <button id="bulkDiscardBtn" class="button" type="button">Start over</button>
                        </p>
                    </div>
                    <div id="bulkCrossModeScreen" style="display:none">
                        <p id="bulkCrossModeText"></p>
                        <p>
                            <button id="bulkAbortOtherBtn" class="button" type="button"></button>
                            <button id="bulkCloseOtherBtn" class="button" type="button">Close</button>
                        </p>
                    </div>
                    <div id="bulkRunScreen" style="display:none">
                        <div class="bulk-progress"><div id="bulkProgressFill"></div></div>
                        <p>
                            <button id="bulkPauseResumeBtn" class="button" type="button">Pause</button>
                            <button id="bulkAbortBtn" class="button" type="button" style="display:none">Abort</button>
                            <button id="bulkStartAgainBtn" class="button" type="button" style="display:none">Start again</button>
                        </p>
                    </div>
                </div>
                <div id="bulkconvertlogwrap" style="display:none;">
                    <div id="bulkconvertlog"></div>
                </div>
            </div>
            <button onclick="openDeleteConvertedFilesPopup()" class="button button-secondary" type="button">Delete converted files</button>
            <div id="purgecachepopup" style="display:none;">
                <div id="purgecachecontent"></div>
            </div>
        </div>
    </td>
</tr>
